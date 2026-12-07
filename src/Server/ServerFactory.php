<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Server;

use haddowg\JsonApi\Exception\NoResourceRegistered;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Pagination\CursorPaginationProfile;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\StorageCastInterface;
use haddowg\JsonApi\Schema\Error\ErrorMessageResolverInterface;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\NestedFieldsetsProfile;
use haddowg\JsonApi\Schema\Profile\ProfileInterface;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApi\Scope\ExactScopeMatcher;
use haddowg\JsonApi\Scope\GrantedScopesProviderInterface;
use haddowg\JsonApi\Scope\ScopeEnforcer;
use haddowg\JsonApi\Scope\ScopeMatcherInterface;
use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApi\Serializer\ResourceLinkContributorInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\DataProvider\RelatedReadRouter;
use haddowg\JsonApiBundle\Event\ServingEvent;
use haddowg\JsonApiBundle\Federation\RemoteTargetLoader;
use haddowg\JsonApiBundle\Federation\RemoteTypeRegistry;
use haddowg\JsonApiBundle\Scope\ScopeTableProvider;
use haddowg\JsonApiBundle\Security\RelationAuthorizer;
use haddowg\JsonApiBundle\Serializer\ProviderReadLoadState;
use haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipCount;
use haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipLinkage;
use haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipPagination;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Builds the immutable core {@see Server} for one declared server from:
 *  - this server's Resource class-strings (the subset of the discovered resources
 *    assigned to it via `#[AsJsonApiResource(server: …)]`), registered through
 *    core's lazy container resolver — this server's own {@see ResourceLocator},
 *    which hands out a per-server instance of any class another server also
 *    resolves — so a Resource can have real constructor
 *    dependencies;
 *  - this server's base URI and JSON:API version;
 *  - the PSR-17 response / stream factories;
 *  - the server-wide default paginator, resolved in order: (1) a
 *    {@see PaginatorInterface} service registered for *this* server
 *    (`haddowg.json_api.default_paginator.<name>`); else (2) a generic one
 *    registered for all servers (`haddowg.json_api.default_paginator`); else (3)
 *    the built-in {@see PagePaginator} whose client-controlled `page[size]` is
 *    capped at `json_api.pagination.max_per_page` (default 100), so every
 *    collection is protected from a page-size DoS without per-resource
 *    configuration; else (4) `null` (cap set to 0) — no server default, so a
 *    collection that resolves to it renders unpaginated. A resource's own
 *    `pagination()` overrides whichever is resolved.
 *
 * One factory is built per declared server in
 * {@see \haddowg\JsonApiBundle\JsonApiBundle::loadExtension()}; the implicit
 * `default` server is just the unnamed one carrying the top-level base_uri/version.
 *
 * It deliberately does **not** install core's PSR-15 `Middleware\*` chain — the
 * bundle drives the request lifecycle from kernel listeners that call
 * {@see Server::dispatch()}. It does call `withHandler()` with the bundle's own
 * read handler so `dispatch()` has a target (core's `dispatch()` throws without
 * one).
 *
 * The built Server is an immutable value, so it is memoized and shared.
 *
 * It also threads the server default `?include` depth cap
 * (`json_api.max_include_depth`, default 3) into the Server through
 * {@see Server::withMaxIncludeDepth()} — a non-positive configured value resolving
 * to `null` (unlimited), which a resource's own `maxIncludeDepth()` may still
 * override per type.
 *
 * It threads the strict query-parameter toggle
 * (`json_api.strict_query_parameters`, default true) into the Server through
 * {@see Server::withStrictQueryParameters()} (docs/configuration.md): when
 * on, an unrecognized top-level query-parameter family is rejected with a `400`
 * {@see \haddowg\JsonApi\Exception\QueryParamUnrecognized}, thrown from
 * `Server::dispatch()` and rendered by the route-scoped exception listener; when
 * off, an unrecognized family is silently ignored (the old behaviour).
 *
 * It threads the server's output timezone (`json_api.output_timezone`, or a named
 * server's own) into the Server through {@see Server::withOutputTimezone()}, so
 * `DateTime` attributes render in that zone unless the field sets its own.
 *
 * When a {@see RelationshipLoadStateInterface} is wired (the reference Doctrine
 * predicate, present only on a Doctrine application), it is threaded into the
 * Server through core's
 * {@see Server::withRelationshipLoadState()} injector so a relation that opted
 * into load-aware linkage can omit `data` rather than force a lazy load; when no
 * predicate is wired the argument is null and core treats every relation as
 * loaded (today's behaviour).
 */
final class ServerFactory
{
    /**
     * The JSON:API profiles registered by default (docs/configuration.md): the four
     * built-ins in the canonical order the OpenAPI `jsonapi.profile` enum advertises
     * them. The order is significant — it is the byte-order the
     * `jsonapi.profile` enum is generated in — and MUST match the Laravel adapter's
     * default for cross-adapter byte-parity. `json_api.profiles` overrides or trims it.
     *
     * @var list<class-string<ProfileInterface>>
     */
    public const array DEFAULT_PROFILES = [
        CursorPaginationProfile::class,
        CountableProfile::class,
        RelationshipQueriesProfile::class,
        NestedFieldsetsProfile::class,
    ];

    private ?Server $server = null;

    /**
     * @param list<class-string<\haddowg\JsonApi\Resource\AbstractResource>>                      $resourceClasses       this server's Resource class-strings
     * @param array<class-string, class-string<\haddowg\JsonApi\Serializer\SerializerInterface>> $serializersByClass    override serializer per Resource class-string, this server only
     * @param array<class-string, class-string<\haddowg\JsonApi\Hydrator\HydratorInterface>>      $hydratorsByClass      override hydrator per Resource class-string, this server only
     * @param array<string, class-string<\haddowg\JsonApi\Serializer\SerializerInterface>>        $standaloneSerializers standalone serializer per type, no resource, this server only
     * @param array<string, class-string<\haddowg\JsonApi\Hydrator\HydratorInterface>>            $standaloneHydrators   standalone hydrator per type, no resource, this server only
     * @param list<class-string<ProfileInterface>>                                                $profiles              the JSON:API profiles this server registers, in registration order (docs/configuration.md); default {@see self::DEFAULT_PROFILES}
     * @param list<string>                                                                        $relatedOnlyTypes      the types this server serves only as related, included or action input types
     */
    public function __construct(
        private readonly ResourceLocator $resources,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly string $baseUri,
        private readonly string $version,
        private readonly OperationHandlerInterface $handler,
        private readonly int $maxPerPage = PagePaginator::DEFAULT_MAX_PER_PAGE,
        private readonly int $maxIncludeDepth = 0,
        private readonly bool $strictQueryParameters = true,
        private readonly ?PaginatorInterface $serverDefaultPaginator = null,
        private readonly ?PaginatorInterface $defaultPaginator = null,
        private readonly ?RelationshipLoadStateInterface $relationshipLoadState = null,
        private readonly ?RequestScopedRelationshipCount $relationshipCount = null,
        private readonly ?RequestScopedRelationshipPagination $relationshipPagination = null,
        private readonly ?RequestScopedRelationshipLinkage $relationshipLinkage = null,
        private readonly ?ResourceLinkContributorInterface $resourceLinkContributor = null,
        private readonly array $resourceClasses = [],
        private readonly array $serializersByClass = [],
        private readonly array $hydratorsByClass = [],
        private readonly array $standaloneSerializers = [],
        private readonly array $standaloneHydrators = [],
        private readonly string $serverName = 'default',
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly ?ErrorMessageResolverInterface $errorMessageResolver = null,
        private readonly array $profiles = self::DEFAULT_PROFILES,
        private readonly ?string $outputTimezone = null,
        private readonly bool $linkObjects = true,
        // Decides per parent whether a rendered relationship carries its data, and
        // whether a flattened `on()` write may land on its related row. Bound to this server in
        // create(); null asks nothing.
        private readonly ?RelationAuthorizer $relationAuthorizer = null,
        private readonly bool $rejectReadOnlyAttributes = false,
        // OAuth scope enforcement: on only when the app supplies the
        // scopes a request grants.
        private readonly ?GrantedScopesProviderInterface $grantedScopes = null,
        private readonly ?ScopeTableProvider $scopeTables = null,
        private readonly ?ScopeMatcherInterface $scopeMatcher = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly array $relatedOnlyTypes = [],
        private readonly ?RelatedReadRouter $relatedReads = null,
        // Puts a value core writes to an entity in the form its column stores; null on
        // an application without Doctrine.
        private readonly ?StorageCastInterface $storageCast = null,
        private readonly int $maxPagePartitions = Server::DEFAULT_MAX_PAGE_PARTITIONS,
        // The remote types each server registers; null when the application has none.
        private readonly ?RemoteTypeRegistry $remoteTypes = null,
        private readonly ?DataProviderRegistry $providers = null,
        private readonly ?\haddowg\JsonApiBundle\Security\ReadableRows $readableRows = null,
    ) {}

    /**
     * The configured, memoized Server for this server's API surface.
     */
    public function create(): Server
    {
        if ($this->server !== null) {
            return $this->server;
        }

        $server = Server::make()
            ->withBaseUri($this->baseUri)
            ->withVersion($this->version)
            ->withPsr17($this->responseFactory, $this->streamFactory)
            ->withRelationshipLoadState($this->loadState())
            // The per-request count seam: a stable holder threaded in once (the
            // Server is memoized), whose batched backing the handler swaps per read
            // so the render emits `meta.total` for ?withCount-named countable
            // relations. Null when no holder is wired — core then
            // omits every relationship-object total.
            ->withRelationshipCount($this->relationshipCount)
            // The per-request relationship-window seam: the same
            // stable-holder indirection as the count seam, threaded in once. The
            // handler swaps its windowed backing per profile read so core renders the
            // relationship-object pagination links for each rendered to-many; null
            // when the profile read did not negotiate, so no such links are emitted.
            ->withRelationshipPagination($this->relationshipPagination)
            // The per-request relationship-LINKAGE seam: the same
            // stable-holder indirection again, threaded in once. The handler swaps its
            // windowed-linkage backing per profile read so core renders a windowed
            // to-many's page-1 linkage WITHOUT the batcher writing it onto the parent
            // property — leaving any column-sharing bystander relation to render its own
            // membership. Null when the profile read did not negotiate, so core reads
            // linkage off the model as before.
            ->withRelationshipLinkage($this->relationshipLinkage)
            // The out-of-band resource-link contributor: merges
            // host-owned, router-generated links onto a rendered resource alongside its
            // author getLinks() (author keys win) — here, a custom action exposed via
            // #[AsJsonApiAction(asLink: true)], security-aware so the link renders only
            // when the requester may invoke the action. Per server (only this server's
            // asLink actions); null when no asLink action is declared on this server, so
            // core renders links exactly as before this seam existed.
            ->withResourceLinkContributor($this->resourceLinkContributor)
            // Related-only types serve no endpoint of their own, so core renders no
            // link to one on their resources or relationship objects.
            ->withRelatedOnlyTypes(...$this->relatedOnlyTypes)
            // The server-wide default paginator (the tail of core's `relation →
            // related resource → server default` fallback), resolved per server.
            ->withDefaultPaginator($this->resolveDefaultPaginator())
            // The server default `?include` depth cap (json_api.max_include_depth);
            // a non-positive value means unlimited (null), which a resource's own
            // maxIncludeDepth() may still override.
            ->withMaxIncludeDepth($this->maxIncludeDepth > 0 ? $this->maxIncludeDepth : null)
            ->withMaxPagePartitions($this->maxPagePartitions)
            // Reject an unrecognized top-level query-parameter family with a 400
            // (json_api.strict_query_parameters, default true; docs/configuration.md). The
            // recognized set is assembled per request from the reserved
            // JSON:API families, the primary resource's declared keys, the always-on
            // `withCount`, and a negotiated profile's keywords — so the Relationship
            // Queries profile's relatedQuery/rQ family (registered via withProfile
            // above) is recognized automatically when the client negotiates it, with
            // no extra registration. False restores the old silent-ignore behaviour.
            ->withStrictQueryParameters($this->strictQueryParameters)
            // The error-message resolver (docs/errors.md): localizes/overrides every
            // error's title/detail per its stable code through the Symfony translator.
            // Null when symfony/translation is absent, so core renders its inline
            // English copy (byte-identical to today).
            ->withErrorMessageResolver($this->errorMessageResolver)
            // The zone DateTime attributes render in unless a field sets its own
            // (json_api.output_timezone, or the named server's own). Core carries it on
            // the registry every resource of this server reads it from; null renders
            // each value in the zone it carries.
            ->withOutputTimezone($this->outputTimezone)
            // Built links render as link objects (json_api.link_objects, or the named
            // server's own), which can carry a describedby; false renders bare strings.
            ->withLinkObjects($this->linkObjects)
            // A write sending an attribute the client cannot write is a 403 rather than
            // ignored (json_api.reject_read_only_attributes, or the named server's own).
            ->withReadOnlyAttributesRejected($this->rejectReadOnlyAttributes)
            // The relation authorizer, bound to this server so it can
            // resolve a polymorphic relation's row type and read this server's security
            // declarations; read lazily, since the server it resolves through is the
            // one being built here.
            ->withRelationAuthorizer($this->relationAuthorizer?->forServer(fn(): ?Server => $this->server, $this->serverName))
            // A number written to a Doctrine decimal column goes in as the string
            // Doctrine reads it as.
            ->withStorageCast($this->storageCast)
            ->withScopeEnforcement($this->scopeEnforcer())
            ->withContainer($this->resources);

        // Register the JSON:API profiles this server recognizes, data-driven from
        // `json_api.profiles` (docs/configuration.md; default {@see self::DEFAULT_PROFILES} —
        // the four built-ins in the canonical order). Registration makes the server
        // RECOGNIZE a profile — it advertises the URI when a client negotiates it, or for
        // Nested Fieldsets when a request narrows an attribute, parses
        // the profile's opt-in query family only under that negotiation, and gates the
        // profile's OpenAPI output (the `jsonapi.profile` enum, the
        // Countable `?withCount` parameter, the Relationship Queries `relatedQuery`
        // parameter, the cursor page marker) on this set. Registration ORDER is the order
        // the `jsonapi.profile` enum advertises them, so it must be stable across adapters.
        foreach ($this->profiles as $profileClass) {
            $server = $server->withProfile(new $profileClass());
        }

        foreach ($this->resourceClasses as $resourceClass) {
            // A resource may override its serializer/hydrator; core
            // resolves the override class through the same container resolver and
            // drives the type's reads/writes through it instead of the resource.
            $server = $server->register(
                $resourceClass,
                $this->serializersByClass[$resourceClass] ?? null,
                $this->hydratorsByClass[$resourceClass] ?? null,
            );
        }

        // Standalone serializer/hydrator capabilities: a type registered
        // with no resource. Core stores the pair; serializerFor()/hydratorFor()
        // resolve the services through the same locator. Serialize-only by default
        // (no routes) — a later slice's operation allow-list exposes endpoints.
        foreach ($this->standaloneTypes() as $type) {
            $server = $server->registerSerializerHydrator(
                $type,
                $this->standaloneSerializers[$type] ?? null,
                $this->standaloneHydrators[$type] ?? null,
            );
        }

        // Types another server owns, rendered here and read from their owner. A remote
        // resource's relation targets its owner didn't include load through each type's
        // own provider.
        $remoteTypes = $this->remoteTypes?->descriptors($this->serverName) ?? [];
        foreach ($remoteTypes as $descriptor) {
            $server = $server->withRemoteType($descriptor);
        }
        if ($remoteTypes !== [] && $this->providers !== null) {
            $server = $server->withRemoteTargetLoader(new RemoteTargetLoader($this->providers, fn(): ?Server => $this->server, $this->readableRows));
        }

        // The serving bridge: one core `serving` handler that
        // turns core's server-level seam (fired once per request inside
        // `Server::dispatch()`, core docs/server.md) into a bundle `ServingEvent`. A
        // ServingEvent subscriber that throws a JsonApiException aborts — the throw
        // propagates out of the closure → out of `dispatch()` → the route-scoped
        // ExceptionListener. Registered only when a dispatcher is wired (the events
        // are an opt-in seam).
        if ($this->dispatcher !== null) {
            $dispatcher = $this->dispatcher;
            $serverName = $this->serverName;
            $server = $server->withServing(
                static function (JsonApiRequestInterface $request) use ($dispatcher, $serverName): void {
                    $dispatcher->dispatch(new ServingEvent($request, $serverName));
                },
            );
        }

        return $this->server = $server->withHandler($this->handler);
    }

    /**
     * The storage load state, wrapped so that a to-many read through its provider
     * renders only the linkage the batcher loaded for it.
     */
    private function loadState(): ?RelationshipLoadStateInterface
    {
        if ($this->relationshipLoadState === null || $this->relatedReads === null) {
            return $this->relationshipLoadState;
        }

        return new ProviderReadLoadState(
            $this->relationshipLoadState,
            $this->relatedReads,
            function (string $type): ?AbstractResource {
                try {
                    return $this->server?->resourceFor($type);
                } catch (NoResourceRegistered) {
                    return null;
                }
            },
            linkagePaginator: fn(RelationInterface $relation): ?PaginatorInterface => $this->server?->linkagePaginator($relation),
        );
    }

    /**
     * The scope enforcer for this server, or `null` when the app grants no scopes. Its
     * table is the one the warmer cached, else built on first use from this server's
     * metadata, which is read only then since it is built from the server.
     */
    private function scopeEnforcer(): ?ScopeEnforcer
    {
        if ($this->grantedScopes === null || $this->scopeTables === null) {
            return null;
        }

        return new ScopeEnforcer(
            $this->grantedScopes,
            $this->scopeTables->builder($this->serverName),
            $this->scopeTables->cachedTable($this->serverName),
            $this->scopeMatcher ?? new ExactScopeMatcher(),
            $this->logger ?? new NullLogger(),
        );
    }

    /**
     * The server-wide default paginator, resolved in precedence order:
     *  1. a {@see PaginatorInterface} service registered for *this* server
     *     (`haddowg.json_api.default_paginator.<name>`) — lets an app install a
     *     cursor/offset strategy on one server;
     *  2. else a generic one registered for all servers
     *     (`haddowg.json_api.default_paginator`);
     *  3. else the built-in {@see PagePaginator} capped at the configured
     *     `json_api.pagination.max_per_page` (a page-size DoS bound, default 100);
     *  4. else `null` (cap set to 0) — no server default, so a collection
     *     resolving to it renders unpaginated.
     *
     * A custom paginator owns its own page-size ceiling, so the `max_per_page`
     * cap applies only to the built-in fallback (3).
     */
    private function resolveDefaultPaginator(): ?PaginatorInterface
    {
        return $this->serverDefaultPaginator
            ?? $this->defaultPaginator
            ?? ($this->maxPerPage > 0 ? PagePaginator::make()->withMaxPerPage($this->maxPerPage) : null);
    }

    /**
     * The distinct types declared by a standalone serializer and/or hydrator.
     *
     * @return list<string>
     */
    private function standaloneTypes(): array
    {
        return \array_values(\array_unique([
            ...\array_keys($this->standaloneSerializers),
            ...\array_keys($this->standaloneHydrators),
        ]));
    }
}
