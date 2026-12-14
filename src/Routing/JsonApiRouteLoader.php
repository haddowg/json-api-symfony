<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Routing;

use haddowg\JsonApiBundle\Action\ActionScope;
use haddowg\JsonApiBundle\Controller\JsonApiController;
use haddowg\JsonApiBundle\Operation\Operation;
use haddowg\JsonApiBundle\Operation\TargetResolver;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;
use haddowg\JsonApiBundle\Server\ServerProvider;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * A Symfony route loader for the custom `type: jsonapi` resource. Emission is
 * **operation-gated**: for every registered type it emits exactly one route per
 * operation that type declares, drawn from the standard set:
 * `GET /{type}` (collection / `FetchCollection`), `POST /{type}` (`Create`),
 * `GET`/`PATCH`/`DELETE` `/{type}/{id}` (`FetchOne` / `Update` / `Delete`). A
 * resource defaults to all five operations; a standalone serializer to none —
 * so read-only, create-only and serialize-only types all fall out of the same
 * mechanism. For any type that declares relations — a full resource, or a
 * resource-less type that declared standalone relations — it
 * additionally emits the relationship endpoints
 * `GET /{type}/{id}/{relationship}` (related resources) and
 * `GET /{type}/{id}/relationships/{relationship}` (relationship linkage), plus
 * `PATCH`/`POST`/`DELETE` on the linkage path (replace/add/remove) when the type
 * exposes Update.
 *
 * Concrete per-type paths are emitted (one literal path per type) rather than a
 * single parametric `/{type}` catch-all, so the router natively `404`s unknown
 * types — matching the bundle's "router-native, no catch-all path parsing"
 * stance. When a type's resource Id field declares a route pattern (via
 * {@see \haddowg\JsonApi\Resource\Field\Id::matchAs()} or the
 * `uuid()`/`ulid()`/`numeric()`/`pattern()` shortcuts), every route that
 * carries `{id}` constrains that segment with it — resolved through the injected
 * {@see IdEncoderResolver} — so a malformed id `404`s at routing before any handler
 * runs. No pattern means the `{id}` stays unconstrained (today's behaviour). Each
 * route carries:
 *  - `_jsonapi_type` — the resource type the {@see TargetResolver} reads;
 *  - `_jsonapi_server` — the server name (`default` for the unnamed import);
 *  - the {@see JsonApiRoute::MARKER} default that scopes the
 *    JSON:API exception listener to these routes only.
 *
 * Multi-server: each routing import names a server through its
 * resource string (`$routes->import('admin', 'jsonapi')`; the bare `.` / empty
 * import is the `default` server). The loader emits only that server's descriptors,
 * stamps each route's `_jsonapi_server` with the resolved name, and namespaces the
 * route names — the `default` server keeps the existing unprefixed
 * `jsonapi.{type}.{action}` names, a named server uses `jsonapi.{server}.{type}.{action}`
 * — so a type exposed on two servers never collides. Prefix/host/condition stay in
 * the application's routing config (Symfony applies the import's `prefix()` to the
 * emitted paths). An unknown or empty server emits nothing.
 *
 * A singleton type is served at `/{uriType}` with no `{id}` segment: `GET` and, when it
 * exposes Update, `PATCH /{uriType}`, its relationship and related routes at
 * `/{uriType}/relationships/{relationship}` and `/{uriType}/{relationship}`, and its
 * actions at `/{uriType}/-actions/{name}`. Each of its routes carries the
 * `_jsonapi_singleton` default ({@see TargetResolver::SINGLETON_ATTRIBUTE}). Nothing else
 * is emitted for it: no collection, create, delete or `/{uriType}/{id}`.
 *
 * The relationship routes additionally carry `_jsonapi_relationship_endpoint`
 * (`true` for the `/relationships/{relationship}` linkage path, `false` for the
 * `/{relationship}` related path) which the {@see TargetResolver} reads to build
 * the relationship-aware {@see \haddowg\JsonApi\Operation\Target}. The four-segment
 * linkage path and the three-segment related path differ in segment count, so they
 * never shadow one another (nor the two-segment `/{type}/{id}` resource route); the
 * linkage route is emitted first so the literal `relationships` segment is never
 * captured as a `{relationship}` name.
 *
 * Types, their URI path segments, and their exposed operations arrive as plain
 * scalar route descriptors built by the
 * {@see \haddowg\JsonApiBundle\DependencyInjection\Compiler\ResourceLocatorPass}
 * (objects are not container-dumpable as a compiled argument), keyed per server.
 * The path uses the segment; route names and the `_jsonapi_type` default keep the
 * JSON:API type.
 */
final class JsonApiRouteLoader extends Loader
{
    public const string ROUTE_TYPE = 'jsonapi';

    /**
     * The route default carrying a custom action's name (the `{action}` segment),
     * read by the {@see \haddowg\JsonApiBundle\EventListener\RequestListener} to
     * branch into the action dispatch path.
     */
    public const string ACTION_ATTRIBUTE = '_jsonapi_action';

    /**
     * The route default carrying a custom action's scope (the {@see ActionScope}
     * case name), so the request listener and registry agree on the resource /
     * collection scope without re-deriving it from the presence of `{id}`.
     */
    public const string ACTION_SCOPE_ATTRIBUTE = '_jsonapi_action_scope';

    /**
     * The route default marking the per-server Atomic Operations endpoint
     * (`POST {path}`), read by the {@see \haddowg\JsonApiBundle\EventListener\RequestListener}
     * to branch into the atomic-batch dispatch path. The route carries NO
     * `_jsonapi_type` — the batch has no single primary resource — so the
     * {@see TargetResolver} returns null for it and the listener must key on this
     * marker instead.
     */
    public const string ATOMIC_ATTRIBUTE = '_jsonapi_atomic';

    /**
     * The route default carrying the path this loader emitted for the route, before
     * any import `prefix` is applied. {@see MountRecordingLoader} compares it with the
     * route's final path to find the server's mount.
     */
    public const string PATH_ATTRIBUTE = '_jsonapi_path';

    /**
     * The route default carrying the server's mount: the import prefix Symfony put in
     * front of {@see PATH_ATTRIBUTE}, e.g. `/api/v5`. Absent when the import has no
     * prefix. Set by {@see MountRecordingLoader}, read by
     * {@see ServerProvider::forRequest()}.
     */
    public const string MOUNT_ATTRIBUTE = '_jsonapi_mount';

    /**
     * The reserved path segment custom actions hang off. It is a
     * **literal** in every action path and must never be captured as a resource
     * `{id}`: a collection-scope action `/{uriType}/-actions/{name}` is three
     * segments — structurally identical to the generic related route
     * `GET /{uriType}/{id}/{relationship}` — so the action route (declared methods
     * only) shields just its own verbs, and any other method would otherwise fall
     * through to the related route with `{id}` = the literal `-actions`. Excluding
     * it from every `{id}` requirement (see {@see idRequirement()}) makes the
     * "the literal `-actions` is never captured as an `{id}`" guarantee hold for
     * *all* methods, not only the ordering between same-method routes.
     */
    private const string RESERVED_ACTIONS_SEGMENT = '-actions';

    /**
     * @param array<string, array<string, array{uriType: string, isResource: bool, hasHydrator: bool, hasRelations: bool, operations: list<string>, relatedOnly?: bool, atomic?: bool, singleton?: bool, tags: list<string>, responses: array<string, list<array{status: int, jobType?: string, raw?: array<string, mixed>, description?: string, mediaType?: string}>>}>> $routeDescriptorsByServer       keyed by server name, then by JSON:API type
     * @param array<string, list<array{uriType: string, type: string, path: string, methods: list<string>, scope: string, name: string, singleton?: bool}>> $actionRouteDescriptorsByServer keyed by server name; the custom-action routes to emit before the generic routes
     * @param ?IdEncoderResolver                                                                                                                          $idEncoders                     resolves each type's route `{id}` pattern (null in a bare scalar-only test wiring)
     */
    public function __construct(
        private readonly array $routeDescriptorsByServer = [],
        private readonly array $actionRouteDescriptorsByServer = [],
        private readonly ?IdEncoderResolver $idEncoders = null,
        private readonly bool $atomicEnabled = false,
        private readonly string $atomicPath = '/operations',
    ) {
        parent::__construct();
    }

    /**
     * @param mixed       $resource the routing resource: a non-empty, non-`.` string names the server; otherwise `default`
     * @param string|null $type     the loader type selector
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();

        $server = $this->serverName($resource);

        // Fail fast on a configuration collision: an atomic path equal to a resource's
        // collection path (`/{uriType}`) on this server would silently shadow that
        // type's `POST` Create — both are `POST {path}`, and the atomic route is emitted
        // first. Detect it at route-loading time and refuse with a clear, named error
        // rather than letting the shadow ship.
        $this->guardAtomicPathCollision($server);

        // The Atomic Operations endpoint (opt-in) is emitted FIRST: it is a single
        // literal path (`POST /operations` by default) carrying no `_jsonapi_type`, so
        // it neither shadows nor is shadowed by the concrete per-type literal paths
        // (`/{uriType}`...). The RequestListener branches on its `_jsonapi_atomic`
        // marker. Emitted before the action + generic routes so the literal path wins
        // its own verb cleanly.
        $this->addAtomicRoute($routes, $server);

        // Custom action routes are emitted FIRST so the literal
        // `-actions` segment is never captured as an `{id}` (a collection-scope
        // action's `/{uriType}/-actions/{action}` would otherwise be shadowed by the
        // related route `/{uriType}/{id}/{relationship}`) or a `{relationship}` name.
        $this->addActionRoutes($routes, $server);

        $descriptors = $this->routeDescriptorsByServer[$server] ?? [];

        foreach ($descriptors as $resourceType => $descriptor) {
            if ($resourceType === '') {
                continue;
            }

            // The path segment may differ from the JSON:API type (e.g. a plural):
            // the descriptor carries it. Route names and the _jsonapi_type default
            // stay the JSON:API type, so Target/serializer resolution and the
            // rendered `type` member are unaffected (docs/routing.md).
            // A related-only type serves no endpoint of its own: no CRUD, relationship
            // or related route.
            if ($descriptor['relatedOnly'] ?? false) {
                continue;
            }

            $uriType = $descriptor['uriType'];
            $operations = $descriptor['operations'];
            $singleton = $descriptor['singleton'] ?? false;

            $defaults = [
                '_controller' => JsonApiController::class,
                TargetResolver::TYPE_ATTRIBUTE => $resourceType,
                '_jsonapi_server' => $server,
                JsonApiRoute::MARKER => true,
            ];
            if ($singleton) {
                $defaults[TargetResolver::SINGLETON_ATTRIBUTE] = true;
            }

            // The default server keeps the existing unprefixed route names; a named
            // server namespaces them so a type exposed on two servers never collides.
            $namePrefix = $server === ServerProvider::DEFAULT_SERVER
                ? 'jsonapi.'
                : \sprintf('jsonapi.%s.', $server);

            // A singleton's one resource is the caller's, at `/{uriType}` with no id.
            $collectionPath = '/' . $uriType;
            $resourcePath = $singleton ? $collectionPath : $collectionPath . '/{id}';
            $relationshipPath = $resourcePath . '/relationships/{relationship}';
            $relatedPath = $resourcePath . '/{relationship}';

            // A resource whose Id field declares a route pattern (matchAs / the
            // uuid()/ulid()/numeric()/pattern() shortcuts) constrains the
            // {id} segment on every route that carries it, so a malformed id 404s at
            // routing before any handler runs. The requirement always excludes the
            // reserved `-actions` segment (see {@see idRequirement()}) so an action
            // path is never shadowed by a generic {id} route on a non-action method.
            $idRequirements = $singleton ? [] : ['id' => $this->idRequirement($resourceType, $server)];

            // One route per declared operation: a type that omits an operation
            // never gets its route, so unexposed verbs are unrouted (the router
            // 404s/405s natively) rather than reaching a handler that refuses.
            if (!$singleton && \in_array(Operation::FetchCollection->value, $operations, true)) {
                $routes->add(
                    \sprintf('%s%s.index', $namePrefix, $resourceType),
                    new Route($collectionPath, $defaults, methods: ['GET']),
                );
            }

            if (!$singleton && \in_array(Operation::Create->value, $operations, true)) {
                $routes->add(
                    \sprintf('%s%s.create', $namePrefix, $resourceType),
                    new Route($collectionPath, $defaults, methods: ['POST']),
                );
            }

            if (\in_array(Operation::FetchOne->value, $operations, true)) {
                $routes->add(
                    \sprintf('%s%s.show', $namePrefix, $resourceType),
                    new Route($resourcePath, $defaults, $idRequirements, methods: ['GET']),
                );
            }

            if (\in_array(Operation::Update->value, $operations, true)) {
                $routes->add(
                    \sprintf('%s%s.update', $namePrefix, $resourceType),
                    new Route($resourcePath, $defaults, $idRequirements, methods: ['PATCH']),
                );
            }

            if (!$singleton && \in_array(Operation::Delete->value, $operations, true)) {
                $routes->add(
                    \sprintf('%s%s.delete', $namePrefix, $resourceType),
                    new Route($resourcePath, $defaults, $idRequirements, methods: ['DELETE']),
                );
            }

            // Relationship routes for any type that declares relations — a full
            // resource (which always bundles relations) or a resource-less type that
            // declared standalone relations via #[AsJsonApiRelations].
            // Gating these per-relation is a later slice.
            if (!$descriptor['hasRelations']) {
                continue;
            }

            // The four-segment linkage route is listed before the three-segment
            // related route so the literal `relationships` segment is never
            // captured as a `{relationship}` name. GET reads linkage; PATCH/POST/
            // DELETE mutate it (replace / add to / remove from the relationship).
            $relationshipDefaults = [...$defaults, TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE => true];

            $routes->add(
                \sprintf('%s%s.relationship.show', $namePrefix, $resourceType),
                new Route($relationshipPath, $relationshipDefaults, $idRequirements, methods: ['GET']),
            );

            // Mutating a relationship updates its parent, so the mutation routes
            // exist only when the type exposes Update.
            if (\in_array(Operation::Update->value, $operations, true)) {
                $routes->add(
                    \sprintf('%s%s.relationship.update', $namePrefix, $resourceType),
                    new Route($relationshipPath, $relationshipDefaults, $idRequirements, methods: ['PATCH']),
                );

                $routes->add(
                    \sprintf('%s%s.relationship.add', $namePrefix, $resourceType),
                    new Route($relationshipPath, $relationshipDefaults, $idRequirements, methods: ['POST']),
                );

                $routes->add(
                    \sprintf('%s%s.relationship.remove', $namePrefix, $resourceType),
                    new Route($relationshipPath, $relationshipDefaults, $idRequirements, methods: ['DELETE']),
                );
            }

            $routes->add(
                \sprintf('%s%s.related.show', $namePrefix, $resourceType),
                new Route(
                    $relatedPath,
                    [...$defaults, TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE => false],
                    $idRequirements,
                    methods: ['GET'],
                ),
            );
        }

        foreach ($routes as $route) {
            $route->setDefault(self::PATH_ATTRIBUTE, $route->getPath());
        }

        return $routes;
    }

    /**
     * Emits the per-server Atomic Operations endpoint (`POST {path}`, opt-in) when
     * the extension is enabled. The route carries the standard JSON:API defaults plus
     * {@see self::ATOMIC_ATTRIBUTE} (`true`) and — deliberately — NO `_jsonapi_type`,
     * so the {@see TargetResolver} returns null and the
     * {@see \haddowg\JsonApiBundle\EventListener\RequestListener} branches on the
     * marker to negotiate the atomic ext, parse `atomic:operations`, and run the batch.
     *
     * The path is a single literal (`/operations` by default), distinct from every
     * concrete per-type literal (`/{uriType}`...), so it neither shadows nor is
     * shadowed by the CRUD/action routes; its single `POST` method keeps it from
     * colliding with a same-path GET a host might add. The route name is
     * `jsonapi[.{server}].atomic_operations`.
     */
    private function addAtomicRoute(RouteCollection $routes, string $server): void
    {
        if (!$this->atomicEnabled) {
            return;
        }

        $namePrefix = $server === ServerProvider::DEFAULT_SERVER
            ? 'jsonapi.'
            : \sprintf('jsonapi.%s.', $server);

        $defaults = [
            '_controller' => JsonApiController::class,
            '_jsonapi_server' => $server,
            JsonApiRoute::MARKER => true,
            self::ATOMIC_ATTRIBUTE => true,
        ];

        $routes->add(
            $namePrefix . 'atomic_operations',
            new Route($this->atomicPath, $defaults, methods: ['POST']),
        );
    }

    /**
     * Refuses, at route-loading time, an Atomic Operations path that would silently
     * shadow a resource's collection-`POST` Create on the same server.
     *
     * The atomic route is `POST {atomicPath}` and a resource's Create is
     * `POST /{uriType}`; the atomic route is emitted first, so if the two paths are
     * identical the resource's Create is unreachable (the atomic route wins the verb).
     * A silent shadow is a latent bug, so this throws a clear configuration error
     * naming the colliding type and path instead — change `json_api.atomic_operations.path`
     * (or the type's `uriType`) to resolve it. A no-op when the extension is disabled.
     */
    private function guardAtomicPathCollision(string $server): void
    {
        if (!$this->atomicEnabled) {
            return;
        }

        foreach ($this->routeDescriptorsByServer[$server] ?? [] as $resourceType => $descriptor) {
            // A singleton serves no POST at its path, so the atomic route shadows nothing.
            if ($resourceType === '' || ($descriptor['singleton'] ?? false)) {
                continue;
            }

            $collectionPath = '/' . $descriptor['uriType'];
            if ($collectionPath !== $this->atomicPath) {
                continue;
            }

            throw new \LogicException(\sprintf(
                'The Atomic Operations path "%s" collides with the collection path of the JSON:API type "%s" '
                . '(uriType "%s") on server "%s": both are served at "POST %s", so the type\'s Create would be '
                . 'silently shadowed. Change json_api.atomic_operations.path or the type\'s uriType so the two differ.',
                $this->atomicPath,
                $resourceType,
                $descriptor['uriType'],
                $server,
                $this->atomicPath,
            ));
        }
    }

    /**
     * Emits the custom-action routes for `$server`,
     * each under the reserved `-actions` segment with the action's author-declared
     * HTTP methods. The single `{action}` segment is emitted as a **literal** (the
     * action's own name), not a parametric `{action}`, so two actions of the same
     * (type, scope) but different methods/inputs never collapse onto one parametric
     * path — each is its own concrete route the router dispatches by method:
     *  - resource scope: `/{uriType}/{id}/-actions/{name}` (4 segments) — the `{id}`
     *    is resolved to an entity before the handler runs; it carries the type's
     *    route `{id}` pattern when one is declared;
     *  - collection scope: `/{uriType}/-actions/{name}` (3 segments) — no id;
     *  - a singleton's resource scope: `/{uriType}/-actions/{name}`, carrying the
     *    `_jsonapi_singleton` default, the caller's id resolved before the handler runs.
     *
     * Each route carries the standard JSON:API defaults plus `_jsonapi_action` (the
     * action name) and `_jsonapi_action_scope` (the scope case name) the request
     * listener branches on. The route name is stable —
     * `jsonapi[.{server}].{type}.action.{scope}.{name}` — honouring an optional
     * `name` override.
     */
    private function addActionRoutes(RouteCollection $routes, string $server): void
    {
        $namePrefix = $server === ServerProvider::DEFAULT_SERVER
            ? 'jsonapi.'
            : \sprintf('jsonapi.%s.', $server);

        foreach ($this->actionRouteDescriptorsByServer[$server] ?? [] as $action) {
            $type = $action['type'];
            $uriType = $action['uriType'];
            $path = $action['path'];
            $scopeName = $action['scope'];
            $methods = $action['methods'];

            $resourceScope = $scopeName === ActionScope::Resource->name;

            $defaults = [
                '_controller' => JsonApiController::class,
                TargetResolver::TYPE_ATTRIBUTE => $type,
                '_jsonapi_server' => $server,
                JsonApiRoute::MARKER => true,
                self::ACTION_ATTRIBUTE => $path,
                self::ACTION_SCOPE_ATTRIBUTE => $scopeName,
            ];

            $requirements = [];

            if ($resourceScope && ($action['singleton'] ?? false)) {
                $defaults[TargetResolver::SINGLETON_ATTRIBUTE] = true;
                $actionPath = \sprintf('/%s/-actions/%s', $uriType, $path);
            } elseif ($resourceScope) {
                $actionPath = \sprintf('/%s/{id}/-actions/%s', $uriType, $path);

                // Constrain {id} with the type's declared id pattern so a
                // malformed id 404s at routing, exactly as the CRUD resource routes;
                // the requirement also excludes the reserved `-actions` segment.
                $requirements['id'] = $this->idRequirement($type, $server);
            } else {
                $actionPath = \sprintf('/%s/-actions/%s', $uriType, $path);
            }

            $routeName = $action['name'] !== ''
                ? $namePrefix . $action['name']
                : \sprintf('%s%s.action.%s.%s', $namePrefix, $type, \strtolower($scopeName), $path);

            $routes->add($routeName, new Route($actionPath, $defaults, $requirements, methods: $methods));
        }
    }

    /**
     * The `{id}` route requirement for `$type` — the inner regex (no anchors;
     * Symfony anchors requirements itself) every route carrying an `{id}` uses.
     *
     * It always excludes the reserved {@see RESERVED_ACTIONS_SEGMENT} via a leading
     * negative lookahead, so the literal `-actions` can never be captured as a
     * resource id — closing the collection-scope action shadow where a
     * non-action method (e.g. `GET /{uriType}/-actions/{name}`) would otherwise fall
     * through to the generic related route `GET /{uriType}/{id}/{relationship}` with
     * `{id}` = `-actions`, bypassing the action's authz/dispatch entirely.
     *
     * When the type's Id field declares a route pattern (matchAs / the
     * uuid()/ulid()/numeric()/pattern() shortcuts), the author pattern is
     * preserved and the lookahead is composed in front of it (so a malformed id
     * still 404s at routing); with no declared pattern the requirement is the
     * single-segment default `[^/]+` (Symfony's implicit placeholder regex), now
     * minus `-actions`.
     */
    private function idRequirement(string $type, string $server): string
    {
        // The pattern of the class this server serves the type with.
        $authorPattern = $this->idEncoders?->routePatternFor($type, $server);

        // With no author pattern, keep Symfony's implicit single-segment placeholder
        // regex (`[^/]+`) so the {id} still cannot span a `/` boundary; the negative
        // lookahead only carves out the reserved `-actions` literal.
        $body = $authorPattern !== null ? '(?:' . $authorPattern . ')' : '[^/]+';

        // The lookahead is anchored to the *segment* boundary — `-actions` followed
        // by the next path separator or the end of the path — NOT `$` (end of the
        // whole string). Symfony embeds the requirement inside a larger compiled
        // matcher regex, so a bare `(?!-actions$)` would only fire when `-actions`
        // is the final segment; a collection-scope action `/{uriType}/-actions/{name}`
        // has `/{name}` after it, so `$` never matches there and the exclusion would
        // silently fail. `(?:/|$)` covers both the followed-by-`/` and trailing cases.
        return \sprintf('(?!%s(?:/|$))%s', \preg_quote(self::RESERVED_ACTIONS_SEGMENT, '#'), $body);
    }

    /**
     * The server name a routing import targets: a non-empty string that is not the
     * bare `.` import marker is the server name; otherwise the implicit `default`.
     */
    private function serverName(mixed $resource): string
    {
        if (\is_string($resource) && $resource !== '' && $resource !== '.') {
            return $resource;
        }

        return ServerProvider::DEFAULT_SERVER;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::ROUTE_TYPE;
    }
}
