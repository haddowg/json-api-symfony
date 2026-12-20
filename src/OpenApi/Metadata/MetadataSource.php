<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\OpenApi\Metadata;

use haddowg\JsonApi\Exception\ErrorCatalogSourceInterface;
use haddowg\JsonApi\OpenApi\Metadata\OperationResponseInterface;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\OpenApi\Tag;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\ConditionalRelationInterface;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Scope\ScopeCatalogInterface;
use haddowg\JsonApi\Scope\ScopeTable;
use haddowg\JsonApi\Serializer\DeclaresDocumentMetaInterface;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\SelfLinkAwareInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\Action\ActionDescriptor;
use haddowg\JsonApiBundle\Action\ActionRegistry;
use haddowg\JsonApiBundle\Atomic\AtomicParticipation;
use haddowg\JsonApiBundle\DataPersister\DataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiBundle\DataPersister\DeclaresWriteRefusalsInterface;
use haddowg\JsonApiBundle\DataPersister\Doctrine\DoctrineDataPersister;
use haddowg\JsonApiBundle\DataPersister\ReportsMovedMembersInterface;
use haddowg\JsonApiBundle\DataPersister\ReportsMovedToOneMemberInterface;
use haddowg\JsonApiBundle\DataPersister\WritesForeignKeysInterface;
use haddowg\JsonApiBundle\DataProvider\Polymorphism;
use haddowg\JsonApiBundle\DataProvider\RelatedReadRouter;
use haddowg\JsonApiBundle\DataProvider\RelationCriteriaFactory;
use haddowg\JsonApiBundle\Http\ResponseHeadersRegistry;
use haddowg\JsonApiBundle\Http\SunsetDate;
use haddowg\JsonApiBundle\OpenApi\DocumentUrlProvider;
use haddowg\JsonApiBundle\Operation\MemberMoveRule;
use haddowg\JsonApiBundle\Operation\Operation;
use haddowg\JsonApiBundle\Operation\RelationFillHook;
use haddowg\JsonApiBundle\Scope\ScopeTableProvider;
use haddowg\JsonApiBundle\Security\OperationSecurityFacts;
use haddowg\JsonApiBundle\Security\ResourceSecurity;
use haddowg\JsonApiBundle\Security\ResourceSecurityRegistry;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;
use haddowg\JsonApiBundle\Server\RouteDescriptorRegistry;
use haddowg\JsonApiBundle\Server\ServerProvider;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;

/**
 * The bundle's implementation of core's OpenAPI metadata contract
 * — it builds, for one server, the {@see ServerMetadataInterface}
 * (with its {@see TypeMetadataInterface} family) the core
 * {@see \haddowg\JsonApi\OpenApi\OpenApiProjector} projects into an OpenAPI document.
 *
 * It reads the live, compiled registry — the per-server route descriptors
 * ({@see RouteDescriptorRegistry}, the authoritative per-server type list with each
 * type's uriType / operations / tags / resource-or-standalone shape), the
 * {@see TypeMetadataResolver} (resource + relations, tolerating a resource-less
 * type), the {@see IdEncoderResolver} (client-id policy), the
 * {@see ActionRegistry} (custom actions), and the optional
 * {@see ResourceSecurityRegistry} (per-operation security intent) — and folds in the
 * config-shaped {@see ServerDocumentConfig} (info / advertised servers / tag
 * definitions / security schemes, wired from `json_api.openapi.*`).
 *
 * **Operation enum mapping**: the bundle's {@see Operation} (route allow-list) and
 * core's {@see OperationType} share the same five case names AND backing values, so a
 * value maps directly via {@see OperationType::tryFrom()}.
 *
 * **Security**: `securedOperations()` reports only *which*
 * operations carry a security expression (never the expression). The mapping follows
 * the runtime enforcement exactly (the {@see \haddowg\JsonApiBundle\Security\ResourceSecuritySubscriber}):
 * `forCreate`/`forUpdate`/`forDelete` gate Create/Update/Delete, `forRead` gates
 * FetchOne (the single-read hook), and `forList` (`securityList`)
 * gates FetchCollection — enforced all-or-nothing before the query at the
 * collection-read hook, so it too is projected here. The security *schemes* +
 * *default requirement* are config — carried on the source's config and surfaced on
 * the {@see ServerMetadata}.
 *
 * **Tags**: a type's tag refs are the explicit descriptor `tags`,
 * else the humanized-type default; the document's tag definitions are the config
 * definitions, unioned with name-only synthesized {@see Tag}s for any
 * referenced-but-undefined tag (config order first, then discovery order).
 */
final class MetadataSource
{
    /**
     * @param array<string, ServerDocumentConfig> $configByServer the per-server document config (info / servers / tags / security), keyed by server name; a server with no entry uses defaults
     * @param bool                                 $atomicEnabled  whether the global Atomic Operations extension is enabled (`json_api.atomic_operations.enabled`); when true every server's document gains the atomic endpoint, mirroring the route loader
     * @param string                               $atomicPath     the path the per-server atomic endpoint is served at (`json_api.atomic_operations.path`, default `/operations`)
     * @param list<ErrorCatalogSourceInterface>    $errorSources   the application's described-error sources, filled by the {@see \haddowg\JsonApiBundle\DependencyInjection\Compiler\ErrorCatalogPass}; every declared server contributes the same set, since an exception class is not server-scoped
     * @param array<string, bool>                  $exampleGeneration whether each server's document carries generated operation examples, keyed by server name; a server left out gets them
     * @param string                               $scopeScheme    the security scheme operation scopes are listed under (`json_api.openapi.security.scope_scheme`)
     * @param list<string>|null                    $atomicScopes   the Atomic Operations endpoint's own scopes (`json_api.atomic_operations.scopes`); null asks the resolver
     * @param bool                                 $validatesRequestDocuments whether the opis linter checks request documents (`json_api.schema_validation`)
     * @param OperationSecurityFacts|(\Closure(): OperationSecurityFacts)|null $securityFacts
     * @param DataPersisterRegistry|(\Closure(): DataPersisterRegistry)|null   $persisters
     * @param RelatedReadRouter|(\Closure(): RelatedReadRouter)|null           $relatedReads
     */
    public function __construct(
        private readonly ServerProvider $servers,
        private readonly RouteDescriptorRegistry $descriptors,
        private readonly TypeMetadataResolver $types,
        private readonly IdEncoderResolver $idEncoders,
        private readonly ActionRegistry $actions,
        private readonly TagNameResolver $tagNames,
        private readonly IncludePathResolver $includePaths,
        private readonly ?ResourceSecurityRegistry $security = null,
        private readonly ?ResourceDescriptionRegistry $descriptions = null,
        private readonly array $configByServer = [],
        private readonly bool $atomicEnabled = false,
        private readonly string $atomicPath = '/operations',
        private readonly array $errorSources = [],
        private readonly ?MountServers $mountServers = null,
        private readonly ?DocumentUrlProvider $documentUrls = null,
        private readonly array $exampleGeneration = [],
        private readonly ?ScopeTableProvider $scopeTables = null,
        private readonly string $scopeScheme = 'oauth2',
        private readonly ?ScopeCatalogInterface $scopeCatalog = null,
        private readonly ?array $atomicScopes = null,
        private readonly ?ResponseHeadersRegistry $responseHeaders = null,
        private OperationSecurityFacts|\Closure|null $securityFacts = null,
        private readonly bool $validatesRequestDocuments = false,
        private DataPersisterRegistry|\Closure|null $persisters = null,
        private RelatedReadRouter|\Closure|null $relatedReads = null,
    ) {}

    // The data-layer collaborators are resolved on first use: a provider or persister
    // may itself depend on this source, through the OperationCatalog.
    private function securityFacts(): ?OperationSecurityFacts
    {
        if ($this->securityFacts instanceof \Closure) {
            $facts = ($this->securityFacts)();
            \assert($facts instanceof OperationSecurityFacts);
            $this->securityFacts = $facts;
        }

        return $this->securityFacts;
    }

    private function persisters(): ?DataPersisterRegistry
    {
        if ($this->persisters instanceof \Closure) {
            $persisters = ($this->persisters)();
            \assert($persisters instanceof DataPersisterRegistry);
            $this->persisters = $persisters;
        }

        return $this->persisters;
    }

    private function relatedReads(): ?RelatedReadRouter
    {
        if ($this->relatedReads instanceof \Closure) {
            $relatedReads = ($this->relatedReads)();
            \assert($relatedReads instanceof RelatedReadRouter);
            $this->relatedReads = $relatedReads;
        }

        return $this->relatedReads;
    }

    /**
     * The complete OpenAPI metadata for `$serverName` (the implicit `default` when
     * null), ready for the core projector.
     */
    public function forServer(?string $serverName = null): ServerMetadataInterface
    {
        $serverName ??= ServerProvider::DEFAULT_SERVER;
        $server = $this->servers->get($serverName);
        $config = $this->configByServer[$serverName] ?? new ServerDocumentConfig();

        $types = $this->typesFor($serverName, $server);

        return new ServerMetadata(
            title: $config->title ?? $this->defaultTitle($serverName),
            version: $config->version ?? '1.0.0',
            description: $config->description,
            contact: $config->contact,
            license: $config->license,
            servers: $config->servers !== [] ? $config->servers : $this->defaultServers($serverName, $server),
            jsonApiVersion: $server->jsonApiVersion(),
            tags: $this->tagDefinitions($config, $types),
            securitySchemes: $config->securitySchemes,
            defaultSecurity: $config->defaultSecurity,
            externalDocs: $config->externalDocs,
            types: $types,
            atomicOperations: $this->atomicOperations(\array_map(static fn(TypeMetadataInterface $type): array => [$serverName, $type], $types)),
            profiles: $this->profileUris($server),
            errorSources: $this->errorSources,
            rendersLinkObjects: $server->rendersLinkObjects(),
            documentUrl: $this->documentUrls?->forServer($serverName),
            rejectsReadOnlyAttributes: $server->rejectsReadOnlyAttributes(),
            rejectsReadOnlyRelationships: $server->rejectsReadOnlyRelationships(),
            generatesExamples: $this->exampleGeneration[$serverName] ?? true,
            scopeTable: $this->scopeTables !== null ? fn(): ScopeTable => $this->scopeTables->forServer($serverName) : null,
            scopeScheme: $this->scopeScheme,
            scopeCatalog: $this->scopeCatalog?->all() ?? [],
            security: $this->securityFor(static fn(): string => $serverName, $types),
            refusesThrough: $this->refusesThroughFor(static fn(): string => $serverName),
            withholdsData: $this->withholdsDataFor(static fn(): string => $serverName),
            pivotRows: $this->relatedReads()?->pivotRows(),
            strictQueryParameters: $server->strictQueryParameters(),
            validatesRequestDocuments: $this->validatesRequestDocuments,
            maxIncludeDepth: $server->maxIncludeDepth(),
        );
    }

    /**
     * Answers {@see ServerMetadata::canDenyAccess()} and
     * {@see ServerMetadata::canRequireAuthentication()} from the declarations and firewall
     * of the server `$serverOf` names for a type, the batch asked about with no type.
     *
     * @param \Closure(?string): string   $serverOf
     * @param list<TypeMetadataInterface> $types
     *
     * @return (\Closure(?TypeMetadataInterface, \haddowg\JsonApi\OpenApi\Metadata\OperationKey, bool): bool)|null
     */
    private function securityFor(\Closure $serverOf, array $types): ?\Closure
    {
        if ($this->securityFacts === null) {
            return null;
        }

        return fn(?TypeMetadataInterface $type, \haddowg\JsonApi\OpenApi\Metadata\OperationKey $operation, bool $access): bool => $access
            ? ($this->securityFacts()?->canDenyAccess($serverOf($type?->type()), $types, $type, $operation) ?? false)
            : ($this->securityFacts()?->canRequireAuthentication($serverOf($type?->type()), $types, $type, $operation) ?? false);
    }

    /**
     * Answers {@see ServerMetadata::canRefuseThrough()} from the declarations of the
     * server `$serverOf` names for the type declaring the hop.
     *
     * @param \Closure(?string): string $serverOf
     *
     * @return (\Closure(\haddowg\JsonApi\Resource\Filter\RelationHop): bool)|null
     */
    private function refusesThroughFor(\Closure $serverOf): ?\Closure
    {
        if ($this->securityFacts === null) {
            return null;
        }

        return fn(\haddowg\JsonApi\Resource\Filter\RelationHop $hop): bool => $this->securityFacts()?->canRefuseThrough($serverOf($hop->parentType), $hop->relation) ?? false;
    }

    /**
     * Whether some caller can be refused a relation's data on a parent's document, as the
     * server `$serverOf` names for the type declaring it decides. With no security facts it
     * answers yes, so no relationship object claims `data` it can't vouch for.
     *
     * @param \Closure(?string): string $serverOf
     *
     * @return \Closure(TypeMetadataInterface, RelationMetadataInterface): bool
     */
    private function withholdsDataFor(\Closure $serverOf): \Closure
    {
        return fn(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool => $this->securityFacts()?->canWithholdRelationData($serverOf($type->type()), $relation) ?? true;
    }

    /**
     * The **combined** OpenAPI metadata spanning every declared server in one document
     * — the source for `multi_server: combined`. It unions every
     * server's types (asserting non-colliding JSON:API types across servers, since one
     * document cannot carry two components for the same type), concatenates the
     * advertised base URIs, and dedupes the tag definitions and security schemes.
     *
     * The `info` block (title / version / description / contact / license / external
     * docs) and the document-level default security come from the `default` server's
     * config — there is one combined document, so it carries one info block; the
     * default server's config is the document-wide config in the single-server-optimized
     * design. The `jsonapi` version is the default server's.
     *
     * @throws \LogicException when two servers declare the same JSON:API type (the
     *                         combined document would need two components for one type)
     */
    public function combined(): ServerMetadataInterface
    {
        $defaultConfig = $this->configByServer[ServerProvider::DEFAULT_SERVER] ?? new ServerDocumentConfig();
        $defaultServer = $this->servers->get(ServerProvider::DEFAULT_SERVER);

        $types = [];
        $typeNames = [];
        $advertised = [];
        $securitySchemes = [];
        $serverOfType = [];
        $strict = false;
        $maxIncludeDepth = $defaultServer->maxIncludeDepth();
        foreach ($this->serverNames() as $serverName) {
            $server = $this->servers->get($serverName);
            // One document answers for every server: a code any of them can raise is offered.
            $strict = $strict || $server->strictQueryParameters();
            if (($maxIncludeDepth ?? 0) < 1 && ($server->maxIncludeDepth() ?? 0) > 0) {
                $maxIncludeDepth = $server->maxIncludeDepth();
            }
            $config = $this->configByServer[$serverName] ?? new ServerDocumentConfig();

            foreach ($this->typesFor($serverName, $server) as $type) {
                if (\in_array($type->type(), $typeNames, true)) {
                    throw new \LogicException(\sprintf(
                        'Cannot build a combined OpenAPI document: the JSON:API type "%s" is declared on more than one server. Combined mode requires non-colliding types across servers.',
                        $type->type(),
                    ));
                }

                $types[] = $type;
                $typeNames[] = $type->type();
                $serverOfType[$type->type()] = $serverName;
            }

            foreach (($config->servers !== [] ? $config->servers : $this->defaultServers($serverName, $server)) as $advertisedServer) {
                $advertised[$advertisedServer->url] ??= $advertisedServer;
            }

            foreach ($config->securitySchemes as $name => $scheme) {
                $securitySchemes[$name] ??= $scheme;
            }
        }

        return new ServerMetadata(
            title: $defaultConfig->title ?? $this->defaultTitle(ServerProvider::DEFAULT_SERVER),
            version: $defaultConfig->version ?? '1.0.0',
            description: $defaultConfig->description,
            contact: $defaultConfig->contact,
            license: $defaultConfig->license,
            servers: \array_values($advertised),
            jsonApiVersion: $defaultServer->jsonApiVersion(),
            tags: $this->tagDefinitions($defaultConfig, $types),
            securitySchemes: $securitySchemes,
            defaultSecurity: $defaultConfig->defaultSecurity,
            externalDocs: $defaultConfig->externalDocs,
            types: $types,
            atomicOperations: $this->atomicOperations(\array_map(static fn(TypeMetadataInterface $type): array => [$serverOfType[$type->type()], $type], $types)),
            // One combined document carries one `jsonapi` object, so its profile enum
            // reflects the default server's registered set (mirroring how the info block
            // and JSON:API version come from the default server).
            profiles: $this->profileUris($defaultServer),
            errorSources: $this->errorSources,
            // Link form and document URL follow the default server too, as the info
            // block does.
            rendersLinkObjects: $defaultServer->rendersLinkObjects(),
            documentUrl: $this->documentUrls?->forServer(ServerProvider::DEFAULT_SERVER),
            rejectsReadOnlyAttributes: $defaultServer->rejectsReadOnlyAttributes(),
            rejectsReadOnlyRelationships: $defaultServer->rejectsReadOnlyRelationships(),
            generatesExamples: $this->exampleGeneration[ServerProvider::DEFAULT_SERVER] ?? true,
            scopeTable: $this->scopeTables !== null ? fn(): ScopeTable => $this->combinedScopeTable() : null,
            scopeScheme: $this->scopeScheme,
            scopeCatalog: $this->scopeCatalog?->all() ?? [],
            // The one atomic endpoint the document lists is the default server's.
            security: $this->securityFor(static fn(?string $type): string => $serverOfType[$type ?? ''] ?? ServerProvider::DEFAULT_SERVER, $types),
            refusesThrough: $this->refusesThroughFor(static fn(?string $type): string => $serverOfType[$type ?? ''] ?? ServerProvider::DEFAULT_SERVER),
            withholdsData: $this->withholdsDataFor(static fn(?string $type): string => $serverOfType[$type ?? ''] ?? ServerProvider::DEFAULT_SERVER),
            pivotRows: $this->relatedReads()?->pivotRows(),
            strictQueryParameters: $strict,
            validatesRequestDocuments: $this->validatesRequestDocuments,
            maxIncludeDepth: $maxIncludeDepth,
        );
    }

    /**
     * Every server's scope table in one: the types do not collide in combined mode, and
     * the one atomic endpoint the document lists is the default server's.
     */
    private function combinedScopeTable(): ScopeTable
    {
        \assert($this->scopeTables !== null);

        $types = [];
        foreach ($this->serverNames() as $serverName) {
            $types += $this->scopeTables->forServer($serverName)->types;
        }

        return new ScopeTable($types, $this->scopeTables->forServer(ServerProvider::DEFAULT_SERVER)->atomic);
    }

    /**
     * The URIs of the JSON:API profiles the built {@see Server} actually registered, in
     * registration order — the set the core projector gates profile-aware OpenAPI output
     * on (the `jsonapi.profile` enum, the Countable `?withCount` parameter, the
     * Relationship Queries `relatedQuery` parameter, and the cursor page marker). Read
     * from the live registry the {@see \haddowg\JsonApiBundle\Server\ServerFactory} built
     * (data-driven from `json_api.profiles`), never hardcoded — so trimming the config
     * trims the advertisement.
     *
     * @return list<string>
     */
    private function profileUris(Server $server): array
    {
        return \array_map(
            static fn(\haddowg\JsonApi\Schema\Profile\ProfileInterface $profile): string => $profile->uri(),
            $server->profiles()->all(),
        );
    }

    /**
     * The Atomic Operations extension endpoint metadata, or `null` when the extension
     * is globally disabled (`json_api.atomic_operations.enabled`). The extension is a
     * single global flag but the endpoint exists per server, so every server's
     * document (and the combined document) carries the same metadata when enabled —
     * mirroring the {@see \haddowg\JsonApiBundle\Routing\JsonApiRouteLoader}, which
     * emits one `POST {path}` per server.
     *
     * The atomic operation carries no per-endpoint security of its own (empty
     * `security()`), so core's projector falls back to the document-level default —
     * the same default-security modelling the rest of the document uses.
     *
     * @param list<array{string, TypeMetadataInterface}> $types each type the document describes, with the server it is registered on
     */
    private function atomicOperations(array $types): ?AtomicOperationsMetadata
    {
        if (!$this->atomicEnabled) {
            return null;
        }

        // The types the executor's pre-flight accepts. When it accepts every type taking a
        // write, the list says nothing a `null` doesn't, and `null` keeps the document as
        // it was before the list existed. Without persisters there is nothing to ask.
        if ($this->persisters() === null) {
            return new AtomicOperationsMetadata($this->atomicPath, scopes: $this->atomicScopes);
        }
        $listed = [];
        $refuses = false;
        foreach ($types as [$serverName, $type]) {
            if (AtomicParticipation::refusal($type->type(), $this->persisterFor($type->type()), $this->descriptors->forType($serverName, $type->type())) === null) {
                $listed[] = $type->type();
            } elseif (\array_filter($type->operations(), static fn(OperationType $operation): bool => $operation !== OperationType::FetchOne && $operation !== OperationType::FetchCollection) !== []) {
                $refuses = true;
            }
        }

        return new AtomicOperationsMetadata($this->atomicPath, scopes: $this->atomicScopes, types: $refuses ? $listed : null);
    }

    /**
     * Builds the type metadata list for one server, in route-descriptor order.
     *
     * @return list<TypeMetadataInterface>
     */
    private function typesFor(string $serverName, Server $server): array
    {
        $types = [];
        foreach ($this->descriptors->forServer($serverName) as $type => $descriptor) {
            if ($type === '') {
                continue;
            }

            $types[] = $this->buildType($server, $serverName, $type, $descriptor);
        }

        return $types;
    }

    /**
     * The declared server names, in a stable order (`default` first), drawn from the
     * route descriptors — the same per-server type source `forServer()` reads.
     *
     * @return list<string>
     */
    private function serverNames(): array
    {
        $names = $this->descriptors->serverNames();
        $ordered = \in_array(ServerProvider::DEFAULT_SERVER, $names, true)
            ? [ServerProvider::DEFAULT_SERVER]
            : [];
        foreach ($names as $name) {
            if ($name !== ServerProvider::DEFAULT_SERVER) {
                $ordered[] = $name;
            }
        }

        return $ordered;
    }

    /**
     * Assembles one type's metadata from its route descriptor + the live registry.
     *
     * @param array{uriType: string, isResource: bool, hasHydrator: bool, hasRelations: bool, operations: list<string>, relatedOnly?: bool, atomic?: bool, singleton?: bool, tags: list<string>, responses: array<string, list<array{status: int, jobType?: string, raw?: array<string, mixed>, description?: string, mediaType?: string}>>} $descriptor
     */
    private function buildType(Server $server, string $serverName, string $type, array $descriptor): TypeMetadata
    {
        $resource = $this->types->resourceFor($server, $type);
        $serverDefaultPaginator = $server->defaultPaginator();

        $relatedOnly = $descriptor['relatedOnly'] ?? false;
        $relations = [];
        foreach ($this->types->relationsFor($server, $type) as $relation) {
            $relations[] = $this->buildRelation($server, $type, $relation, $serverDefaultPaginator, !$relatedOnly);
        }

        $operations = $this->operations($descriptor['operations']);

        $actions = [];
        foreach ($this->actions->forServerType($serverName, $type) as $action) {
            $actions[] = new ActionMetadata($this->withResolvedTags($action, $descriptor['tags'], $type), $this->actions->documentMetaFor($action), $this->actions->requestMetaFor($action));
        }

        // The resolved paginator self-describes its `page[…]` object schema (a `oneOf`
        // menu for a MultiPaginator); `null` when the type is unpaginated (no `page`
        // parameter at all). The projector emits the whole `page` family as one
        // deepObject parameter carrying this schema — no central paginator switch.
        $paginator = $resource?->pagination($serverDefaultPaginator);
        $pageSchema = $paginator?->describePageSchema();

        $declaredDeprecation = $this->responseHeaders?->declaredDeprecationFor($type, $serverName);

        // The root safeguards and the self link opt-out apply through the serializer the
        // server renders the type with.
        $serializer = $server->hasSerializerFor($type) ? $server->serializerFor($type) : null;
        $includeControls = $serializer instanceof IncludeControlsInterface ? $serializer : null;

        return new TypeMetadata(
            type: $type,
            uriType: $descriptor['uriType'],
            hasFields: $resource !== null,
            fields: $resource !== null ? $resource->allFields() : [],
            relations: $relations,
            operations: $operations,
            securedOperations: $this->securedOperations($serverName, $type, $operations),
            publicOperations: $this->publicOperations($serverName, $type, $operations),
            allowsClientId: $this->idEncoders->allowsClientIdFor($type, $serverName),
            requiresClientId: $this->idEncoders->requiresClientIdFor($type, $serverName),
            // The type's {id} route requirement (the un-anchored regex fragment a
            // uuid()/ulid()/numeric()/pattern()/matchAs() id declares), or null for an
            // unconstrained id (any non-empty string). Core's OperationProjector anchors
            // it onto the OAS {id} parameter as `^(?:<fragment>)$`.
            idPattern: $this->idEncoders->routePatternFor($type, $serverName),
            pageSchema: $pageSchema,
            countable: $resource?->isCountable() ?? false,
            alwaysCounts: self::alwaysCounts($paginator),
            filters: $resource !== null ? $resource->allFilters() : [],
            // allSorts(), not sorts(): the runtime accepts the field-derived sortables
            // (every `->sortable()` field) UNION the explicit sorts() overrides, so the
            // document must enumerate the same full set — otherwise a resource that
            // relies on `->sortable()` fields (the common case, no sorts() override)
            // would emit no `sort` parameter while `?sort=field` works.
            sorts: $resource !== null ? \array_values($resource->allSorts()) : [],
            actions: $actions,
            // A related-only type has no operations to group, so it names no tag.
            tags: $relatedOnly ? [] : $this->typeTags($descriptor['tags'], $type),
            // The OpenAPI description overrides (docs/openapi.md), each resolved with
            // precedence resource method hook -> attribute override -> null (the
            // projector then supplies the generated default). A standalone serializer
            // has no resource and serves no CRUD operations, so both are naturally
            // empty for it.
            description: $resource?->getDescription() ?? $this->descriptions?->descriptionFor($type, $serverName),
            operationDescriptions: $this->operationDescriptions($resource, $type, $serverName),
            // The per-operation response overrides declared on #[AsJsonApiResource]
            // (rehydrated from the descriptor's scalar form); an operation with no
            // override falls back to the core default in TypeMetadata::responsesFor().
            responseOverrides: $this->responseOverrides($descriptor['responses']),
            includablePaths: $resource !== null ? $this->includePaths->pathsFor($server, $type) : [],
            // The declared vendor extensions (docs/openapi.md). Core stamps the
            // type-wide set on every operation, then merges a CRUD operation's set,
            // then the set named for the operation.
            extensions: $this->descriptions?->extensionsFor($type, $serverName) ?? [],
            operationExtensions: $this->operationExtensions($type, $serverName),
            namedOperationExtensions: $this->descriptions?->namedOperationExtensionsFor($type, $serverName) ?? [],
            // Same precedence as the descriptions: the resource's getSingularName()
            // hook, then the #[AsJsonApiResource(singular:)] attribute.
            singularName: $this->nonBlank($resource?->getSingularName()) ?? $this->descriptions?->singularFor($type, $serverName),
            operationExamples: $this->descriptions?->operationExamplesFor($type, $serverName) ?? [],
            declaredLinks: $resource?->allLinks() ?? [],
            operationScopes: $this->descriptions?->operationScopesFor($type, $serverName) ?? [],
            resourceClass: $resource !== null ? $resource::class : ($server->hasSerializerFor($type) ? $server->serializerFor($type)::class : null),
            actionLinks: $resource?->allActionLinks() ?? [],
            // The same declaration that drives the Deprecation and Sunset headers, minus
            // the json_api.defaults layered under it at runtime.
            deprecated: $declaredDeprecation !== null && ($declaredDeprecation->deprecation === true || \is_string($declaredDeprecation->deprecation)),
            sunset: SunsetDate::parse($declaredDeprecation?->sunset),
            deprecatedOperations: $this->responseHeaders?->deprecatedOperationsFor($type, $serverName) ?? [],
            relatedOnly: $relatedOnly,
            defaultSort: $resource !== null ? \array_values($resource->defaultSort()) : [],
            sortExample: $resource?->sortExample(),
            allowedIncludePaths: $includeControls?->getAllowedIncludePaths(),
            excludedIncludePaths: $includeControls?->getExcludedIncludePaths() ?? [],
            maxIncludeDepth: $includeControls?->maxIncludeDepth(),
            singleton: $descriptor['singleton'] ?? false,
            documentMeta: self::documentMetaDeclarer($resource ?? ($server->hasSerializerFor($type) ? $server->serializerFor($type) : null)),
            requestMeta: $resource ?? ($server->hasHydratorFor($type) ? $server->hydratorFor($type) : null),
            resourceMeta: $resource ?? ($server->hasSerializerFor($type) ? $server->serializerFor($type) : null),
            emitsSelfLink: !$serializer instanceof SelfLinkAwareInterface || $serializer->emitsSelfLink(),
        );
    }

    /**
     * The resource, or a composed type's serializer, when it declares its top-level
     * document meta.
     */
    private static function documentMetaDeclarer(?object $declarer): ?DeclaresDocumentMetaInterface
    {
        return $declarer instanceof DeclaresDocumentMetaInterface ? $declarer : null;
    }

    /**
     * The per-CRUD-operation OpenAPI description overrides for `$type`, keyed by
     * {@see OperationType::value}, each resolved with precedence: the resource's
     * {@see \haddowg\JsonApi\Resource\AbstractResource::describeOperation()} method hook,
     * then the `#[AsJsonApiResource(operationDescriptions:)]` attribute override, then
     * `null` (the projector emits the generated default). Only the five CRUD operations
     * carry a description; relationship/related operations are described via the
     * relation's own `describedAs()`.
     *
     * @return array<string, ?string>
     */
    private function operationDescriptions(?AbstractResource $resource, string $type, string $serverName): array
    {
        $descriptions = [];
        foreach (OperationType::resourceOperations() as $operation) {
            $value = $resource?->describeOperation($operation)
                ?? $this->descriptions?->operationDescriptionFor($type, $operation, $serverName);
            if ($value !== null) {
                $descriptions[$operation->value] = $value;
            }
        }

        return $descriptions;
    }

    /**
     * The per-CRUD-operation vendor extensions declared for `$type`, keyed by
     * {@see OperationType::value}, omitting operations that declare none.
     *
     * @return array<string, array<string, mixed>>
     */
    private function operationExtensions(string $type, string $serverName): array
    {
        $extensions = [];
        foreach (OperationType::resourceOperations() as $operation) {
            $set = $this->descriptions?->operationExtensionsFor($type, $operation, $serverName) ?? [];
            if ($set !== []) {
                $extensions[$operation->value] = $set;
            }
        }

        return $extensions;
    }

    private function buildRelation(Server $server, string $type, RelationInterface $relation, ?PaginatorInterface $serverDefault, bool $ownerServesEndpoints): RelationMetadata
    {
        // Only a to-many relation has a related collection to paginate. Its page
        // schema comes from the paginator the related and relationship endpoints
        // serve: the relation's own, else the related resource's, else the server
        // default. A polymorphic to-many has no single related resource, as at runtime.
        $paginator = null;
        $relatedResource = null;
        if ($relation->isToMany()) {
            $relatedTypes = $relation->relatedTypes();
            $relatedResource = Polymorphism::isMonomorphic($relation) ? $this->types->resourceFor($server, $relatedTypes[0]) : null;
            $paginator = RelationCriteriaFactory::resolvePaginator($relation, $relatedResource, $serverDefault);
        }

        return new RelationMetadata(
            $relation,
            $paginator?->describePageSchema(),
            $this->includePaths->relatedPathsFor($server, $relation),
            self::alwaysCounts($paginator),
            $ownerServesEndpoints,
            $relatedResource,
            fn(): bool => $this->refusesForeignKeyDetachment($server, $relation) ?? self::canRefuseDetachment($this->persisterFor($type), $type, $relation),
            fn(): bool => $this->canMissLinkage($this->persisterFor($type), $type, $relation),
            fn(): bool => $this->canRefuseMemberMove($server, $type, $relation),
        );
    }

    private function persisterFor(string $type): ?DataPersisterInterface
    {
        $persisters = $this->persisters();

        return $persisters?->supportsType($type) === true ? $persisters->forType($type) : null;
    }

    /**
     * Whether a write through `$relation`'s foreign key can be refused for clearing a key
     * storage requires, as the related type's persister reports it, or `null` when the
     * relation declares no foreign key.
     */
    private function refusesForeignKeyDetachment(Server $server, RelationInterface $relation): ?bool
    {
        if (ForeignKey::nameOf($relation) === null) {
            return null;
        }
        // A fill hook writes the relation, so its foreign key is never cleared by the writer.
        if (RelationFillHook::declaredOn($relation)) {
            return false;
        }

        $foreignKey = ForeignKey::of($relation, $server);
        $relatedType = $relation->relatedTypes()[0] ?? '';
        $writer = $this->persisterFor($relatedType);

        return $foreignKey === null || !$writer instanceof WritesForeignKeysInterface || $writer->requiresForeignKey($relatedType, $foreignKey);
    }

    /**
     * Whether a write through `$relation` can meet a member that may not change parent:
     * each member has one parent, because the relation is written through a foreign key
     * or the persister reports its moves, and the related type's to-one back to the parent
     * refuses replacement outright or by a predicate.
     */
    private function canRefuseMemberMove(Server $server, string $type, RelationInterface $relation): bool
    {
        $persister = $this->persisterFor($type);
        $singleParent = match (true) {
            ForeignKey::nameOf($relation) !== null => !RelationFillHook::declaredOn($relation),
            $persister instanceof DoctrineDataPersister => $persister->canMoveMembers($type, $relation),
            $relation->isToMany() => $persister instanceof ReportsMovedMembersInterface,
            default => $persister instanceof ReportsMovedToOneMemberInterface,
        };
        if (!$singleParent) {
            return false;
        }

        $inverse = MemberMoveRule::inverseOf($server, $type, $relation, $persister);

        // A to-one that can't say whether it has a predicate may have one.
        return $inverse !== null
            && (!$inverse->allowsReplace() || !$inverse instanceof ConditionalRelationInterface || $inverse->hasMutationPredicate(Mode::Replace));
    }

    /**
     * A persister that declares its write refusals answers for itself, and one that
     * doesn't may refuse.
     */
    private static function canRefuseDetachment(?DataPersisterInterface $persister, string $type, RelationInterface $relation): bool
    {
        if ($persister === null) {
            return false;
        }

        return !$persister instanceof DeclaresWriteRefusalsInterface || $persister->canRefuseDetachment($type, $relation);
    }

    /**
     * Linkage to a related type a provider serves is checked against it before the
     * write. Otherwise a persister that declares its write refusals answers for itself,
     * and one that doesn't may refuse.
     */
    private function canMissLinkage(?DataPersisterInterface $persister, string $type, RelationInterface $relation): bool
    {
        $reads = $this->relatedReads();
        foreach ($relation->relatedTypes() as $relatedType) {
            if ($reads === null || $reads->servesType($relatedType)) {
                return true;
            }
        }

        if ($persister === null) {
            return false;
        }

        return !$persister instanceof DeclaresWriteRefusalsInterface || $persister->canMissLinkage($type, $relation);
    }

    /**
     * Whether a collection served by `$paginator` carries its total on every request,
     * by the same rule the {@see \haddowg\JsonApiBundle\Operation\CrudOperationHandler}
     * applies: the paginator's `withCount()` opt-in, and never for a cursor window.
     */
    private static function alwaysCounts(?PaginatorInterface $paginator): bool
    {
        return $paginator !== null && !$paginator instanceof CursorPaginator && $paginator->wantsCount();
    }

    /**
     * Maps the descriptor's bundle {@see Operation} value strings to core
     * {@see OperationType} (the two enums share backing values), dropping any unknown value.
     *
     * @param list<string> $operations
     *
     * @return list<OperationType>
     */
    private function operations(array $operations): array
    {
        $mapped = [];
        foreach ($operations as $value) {
            $operation = Operation::tryFrom($value);
            if ($operation === null) {
                continue;
            }

            $type = OperationType::tryFrom($operation->value);
            if ($type !== null && !\in_array($type, $mapped, true)) {
                $mapped[] = $type;
            }
        }

        return $mapped;
    }

    /**
     * Rehydrates the descriptor's scalar per-operation response declarations into the
     * typed core {@see OperationResponseInterface} objects the projector reads, keyed by
     * {@see OperationType::value}. An operation with no override is absent (TypeMetadata
     * then falls back to the core default); a malformed entry is dropped defensively.
     *
     * @param array<string, list<array{status: int, jobType?: string, raw?: array<string, mixed>, description?: string, mediaType?: string}>> $responses
     *
     * @return array<string, non-empty-list<OperationResponseInterface>>
     */
    private function responseOverrides(array $responses): array
    {
        $out = [];
        foreach ($responses as $operationValue => $entries) {
            $operation = OperationType::tryFrom($operationValue);
            if ($operation === null) {
                continue;
            }

            $rehydrated = [];
            foreach ($entries as $entry) {
                $rehydrated[] = new DeclaredOperationResponse($entry['status'], $entry['jobType'] ?? null);
            }

            if ($rehydrated !== []) {
                $out[$operation->value] = $rehydrated;
            }
        }

        return $out;
    }

    /**
     * The subset of `$operations` carrying a security expression,
     * resolved from the {@see ResourceSecurityRegistry} on `$serverName` exactly as the subscriber
     * enforces it: create/update/delete gate their like-named operation; read gates
     * FetchOne; and list (`securityList`) gates FetchCollection (the all-or-nothing
     * collection-read gate). Empty when the type declared no security.
     *
     * @param list<OperationType> $operations
     *
     * @return list<OperationType>
     */
    private function securedOperations(string $serverName, string $type, array $operations): array
    {
        // Secured (documented with `security` + 401): an enforced expression OR the
        // documentation-only `true` (an external firewall enforces it).
        return $this->securityOperations($serverName, $type, $operations, static fn(string|bool|null $value): bool => \is_string($value) || $value === true);
    }

    /**
     * The operations the type declared **public** (`security*: false`) — documented with
     * an operation-level `security: []` and no 401, overriding the document default.
     *
     * @param list<OperationType> $operations
     *
     * @return list<OperationType>
     */
    private function publicOperations(string $serverName, string $type, array $operations): array
    {
        return $this->securityOperations($serverName, $type, $operations, static fn(string|bool|null $value): bool => $value === false);
    }

    /**
     * The exposed operations whose resolved {@see ResourceSecurity} declaration matches
     * `$matches`, in operation order — the projection of the per-operation declarations
     * onto {@see OperationType}. `read` maps to the single-resource read
     * (`AfterFetchOneEvent`) and `list` to the collection read
     * (`BeforeFetchCollectionEvent`); both fall back to the `security` default.
     *
     * @param list<OperationType>            $operations
     * @param \Closure(string|bool|null): bool $matches
     *
     * @return list<OperationType>
     */
    private function securityOperations(string $serverName, string $type, array $operations, \Closure $matches): array
    {
        $security = $this->security?->securityFor($type, $serverName);
        if ($security === null) {
            return [];
        }

        $resolved = [
            [OperationType::Create, $security->forCreate()],
            [OperationType::Update, $security->forUpdate()],
            [OperationType::Delete, $security->forDelete()],
            [OperationType::FetchOne, $security->forRead()],
            // The collection read (`securityList`, falling back to the `security`
            // default) — gated at runtime before the query by the BeforeFetchCollection
            // hook, and projected here so the doc's `security`/`401` match.
            [OperationType::FetchCollection, $security->forList()],
        ];

        $result = [];
        foreach ($resolved as [$operationType, $value]) {
            if ($matches($value) && \in_array($operationType, $operations, true) && !\in_array($operationType, $result, true)) {
                $result[] = $operationType;
            }
        }

        return $result;
    }

    /**
     * The OpenAPI tag refs for a type: the explicit descriptor refs, else the
     * humanized-type default.
     *
     * @param list<string> $explicit
     *
     * @return list<string>
     */
    private function typeTags(array $explicit, string $type): array
    {
        return $explicit !== [] ? $explicit : [$this->tagNames->defaultFor($type)];
    }

    /**
     * Re-resolves an action's tag refs against the contract default:
     * the descriptor already inherited the mount type's *explicit* resource tags at
     * compile time, but a resource that declared none left the action's tags empty —
     * so an action with empty tags inherits the same humanized-type default the
     * resource gets. Returns the descriptor unchanged when it already carries tags.
     *
     * @param list<string> $resourceTags
     */
    private function withResolvedTags(ActionDescriptor $action, array $resourceTags, string $type): ActionDescriptor
    {
        if ($action->tags !== []) {
            return $action;
        }

        $tags = $this->typeTags($resourceTags, $type);

        return new ActionDescriptor(
            $action->type,
            $action->path,
            $action->methods,
            $action->scope,
            $action->input,
            $action->inputType,
            $action->outputType,
            $action->responds,
            $action->security,
            $action->handlerServiceId,
            $action->server,
            $tags,
            $action->asLink,
            $action->summary,
            $action->description,
            $action->accepts,
            $action->example,
            $action->readOnly,
            $action->destructive,
            $action->idempotent,
            $action->extensions,
            $action->scopes,
            $action->deprecated,
            $action->filters,
        );
    }

    /**
     * The document-root tag definitions: the config definitions
     * (authoritative, in config order) unioned with a name-only synthesized
     * {@see Tag} for every tag a type/action references but config did not define, in
     * discovery order.
     *
     * @param list<TypeMetadataInterface> $types
     *
     * @return list<Tag>
     */
    private function tagDefinitions(ServerDocumentConfig $config, array $types): array
    {
        $definitions = [];
        $seen = [];
        foreach ($config->tagDefinitions as $tag) {
            if (!\in_array($tag->name, $seen, true)) {
                $definitions[] = $tag;
                $seen[] = $tag->name;
            }
        }

        foreach ($this->referencedTagNames($types) as $name) {
            if (!\in_array($name, $seen, true)) {
                $definitions[] = new Tag($name);
                $seen[] = $name;
            }
        }

        return $definitions;
    }

    /**
     * Every tag name referenced by a type or its actions, in discovery order (type
     * order, then per-type the type's tags, then each action's tags).
     *
     * @param list<TypeMetadataInterface> $types
     *
     * @return list<string>
     */
    private function referencedTagNames(array $types): array
    {
        $names = [];
        foreach ($types as $type) {
            foreach ($type->tags() as $name) {
                if (!\in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
            foreach ($type->actions() as $action) {
                foreach ($action->tags() as $name) {
                    if (!\in_array($name, $names, true)) {
                        $names[] = $name;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * @return list<\haddowg\JsonApi\OpenApi\Server>
     */
    private function defaultServers(string $serverName, Server $server): array
    {
        $baseUri = $server->baseUri();
        if ($baseUri !== '') {
            return [new \haddowg\JsonApi\OpenApi\Server($baseUri)];
        }

        return $this->mountServers?->forServer($serverName) ?? [];
    }

    private function defaultTitle(string $serverName): string
    {
        return $serverName === ServerProvider::DEFAULT_SERVER
            ? 'JSON:API'
            : \sprintf('JSON:API (%s)', $serverName);
    }

    private function nonBlank(?string $value): ?string
    {
        return $value !== null && \trim($value) !== '' ? $value : null;
    }
}
