<?php

declare(strict_types=1);

use haddowg\JsonApiBundle\Controller\JsonApiController;
use haddowg\JsonApiBundle\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiBundle\DataPersister\Doctrine\DoctrineDataPersister;
use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineDataProvider;
use haddowg\JsonApiBundle\EventListener\ExceptionListener;
use haddowg\JsonApiBundle\EventListener\RequestListener;
use haddowg\JsonApiBundle\EventListener\ViewListener;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Operation\CrudOperationHandler;
use haddowg\JsonApiBundle\Operation\TargetResolver;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use haddowg\JsonApiBundle\Routing\MountRecordingLoader;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;
use haddowg\JsonApiBundle\Server\RelationsRegistry;
use haddowg\JsonApiBundle\Server\ResourceLocator;
use haddowg\JsonApiBundle\Server\ServerProvider;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;
use haddowg\JsonApiBundle\Validation\ConstraintTranslator;
use haddowg\JsonApiBundle\Validation\FilterValueValidator;
use haddowg\JsonApiBundle\Validation\JsonPointerBuilder;
use haddowg\JsonApiBundle\Validation\ResourceValidator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * Bundle service wiring.
 *
 * Registers the PSR-7 <-> HttpFoundation bridge, the immutable Server factory and
 * its provider, the CRUD operation handler, the data-provider and data-persister
 * SPI registries, the Target resolver + route loader, and the three kernel
 * listeners that drive the request lifecycle. Global/vendor classes are
 * referenced inline with a leading backslash (the CS config disables
 * global_namespace_import).
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->private();

    // --- PSR-17 factories (Nyholm) + the HttpFoundation <-> PSR-7 bridge -------

    $services->set(\Nyholm\Psr7\Factory\Psr17Factory::class);
    $services->alias(\Psr\Http\Message\ResponseFactoryInterface::class, \Nyholm\Psr7\Factory\Psr17Factory::class);
    $services->alias(\Psr\Http\Message\StreamFactoryInterface::class, \Nyholm\Psr7\Factory\Psr17Factory::class);
    $services->alias(\Psr\Http\Message\ServerRequestFactoryInterface::class, \Nyholm\Psr7\Factory\Psr17Factory::class);
    $services->alias(\Psr\Http\Message\UploadedFileFactoryInterface::class, \Nyholm\Psr7\Factory\Psr17Factory::class);

    $services->set(\Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory::class)
        ->args([
            \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Psr\Http\Message\ServerRequestFactoryInterface::class),
            \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Psr\Http\Message\StreamFactoryInterface::class),
            \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Psr\Http\Message\UploadedFileFactoryInterface::class),
            \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Psr\Http\Message\ResponseFactoryInterface::class),
        ]);

    $services->set(\Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory::class);

    // --- Resource discovery + Server -----------------------------------------

    // The locator's arguments are filled by ResourceLocatorPass from the tagged
    // Resource services (a class-string-keyed service locator + the class list).
    $services->set(ResourceLocator::class)
        ->args(['$services' => null, '$classes' => []]);

    // The per-server ServerFactory services and the ServerProvider are registered
    // in JsonApiBundle::loadExtension() (one factory per declared server),
    // not here — the server map is only known once the extension config is read.

    // The type-keyed registry of standalone relations providers; the
    // ResourceLocatorPass fills its locator argument from the tagged providers
    // (mirroring the ResourceLocator's $services), so a resource-less type can
    // still declare relations.
    $services->set(RelationsRegistry::class)
        ->args(['$providers' => null]);

    // The resource-presence-aware metadata lookup the CRUD engine resolves a
    // type's resource/relations through, so a bare serializer/hydrator pair (no
    // resource) is tolerated without per-type branching. It sources
    // relations resource-first then from the RelationsRegistry (autowired).
    $services->set(TypeMetadataResolver::class);

    // The per-server, per-type route descriptor map (uriType / operations / tags /
    // resource-or-standalone shape) surfaced as a service so the OpenAPI
    // MetadataSource can enumerate a server's types — the same scalar descriptors
    // the ResourceLocatorPass hands to the JsonApiRouteLoader. Its argument is
    // filled by that pass.
    $services->set(\haddowg\JsonApiBundle\Server\RouteDescriptorRegistry::class)
        ->args(['$descriptorsByServer' => []]);

    // --- OpenAPI metadata source ----------------------------

    // The pure helpers the MetadataSource composes: the humanized-type tag-name
    // default and the include-path graph walk (autowired from the
    // TypeMetadataResolver). The page schema each paginator self-describes needs no
    // resolver service.
    $services->set(\haddowg\JsonApiBundle\OpenApi\Metadata\TagNameResolver::class);
    $services->set(\haddowg\JsonApiBundle\OpenApi\Metadata\IncludePathResolver::class);

    // The type-keyed registry of declarative OpenAPI description overrides
    // (#[AsJsonApiResource(description:, operationDescriptions:)], docs/openapi.md)
    // and vendor extensions (extensions:, operationExtensions:, docs/openapi.md)
    // and operation example overrides (operationExamples:);
    // its arguments are filled by the ResourceDescriptionPass. Descriptions are
    // layered by the MetadataSource beneath each resource's
    // getDescription()/describeOperation() method hooks.
    $services->set(\haddowg\JsonApiBundle\OpenApi\Metadata\ResourceDescriptionRegistry::class)
        ->args(['$descriptions' => [], '$extensions' => [], '$servers' => [], '$examples' => [], '$scopes' => []]);

    // The bundle implementation of core's OpenAPI metadata contract: it builds a
    // ServerMetadataInterface (+ its TypeMetadataInterface family) per server from
    // the live registry. The ResourceSecurityRegistry is optional (present only
    // when symfony/security-core is installed), so it is injected ->nullOnInvalid();
    // the per-server document config (info / servers / tags / security schemes) is
    // empty here and wired from json_api.openapi.* config by the extension.
    $services->set(\haddowg\JsonApiBundle\OpenApi\Metadata\MetadataSource::class)
        ->arg('$security', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Security\ResourceSecurityRegistry::class)->nullOnInvalid())
        ->arg('$descriptions', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\OpenApi\Metadata\ResourceDescriptionRegistry::class))
        ->arg('$configByServer', [])
        // The application's described-error sources; filled by the ErrorCatalogPass from
        // `json_api.error_codes.paths` + the ERROR_SOURCE_TAG services. Empty here so a
        // container without the pass still builds.
        ->arg('$errorSources', [])
        // The global Atomic Operations config (opt-in, default off): the same params
        // the JsonApiRouteLoader reads. When enabled, every server's OpenAPI document
        // gains the atomic POST {path} endpoint (mirroring the per-server route).
        ->arg('$atomicEnabled', '%haddowg_json_api.atomic_operations.enabled%')
        ->arg('$atomicPath', '%haddowg_json_api.atomic_operations.path%')
        // An empty base_uri advertises the server's recorded route mounts as relative
        // servers.
        ->arg('$mountServers', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\OpenApi\Metadata\MountServers::class))
        // Closures, because a provider or persister may take the OperationCatalog, which
        // reads this source. Only reading the facts reaches the data layer.
        ->arg('$securityFacts', \Symfony\Component\DependencyInjection\Loader\Configurator\service_closure(\haddowg\JsonApiBundle\Security\OperationSecurityFacts::class))
        ->arg('$persisters', \Symfony\Component\DependencyInjection\Loader\Configurator\service_closure(DataPersisterRegistry::class))
        ->arg('$relatedReads', \Symfony\Component\DependencyInjection\Loader\Configurator\service_closure(\haddowg\JsonApiBundle\DataProvider\RelatedReadRouter::class));

    // Which operations the security layer can refuse, for the error codes each operation
    // documents: the declared expressions, and the firewall and access_control in front
    // of each route when symfony/security-bundle is installed.
    $services->set(\haddowg\JsonApiBundle\Security\RouteFirewall::class)
        ->args([
            \Symfony\Component\DependencyInjection\Loader\Configurator\service('router')->nullOnInvalid(),
            \Symfony\Component\DependencyInjection\Loader\Configurator\service('security.firewall.map')->nullOnInvalid(),
            \Symfony\Component\DependencyInjection\Loader\Configurator\service('security.access_map')->nullOnInvalid(),
        ]);
    $services->set(\haddowg\JsonApiBundle\Security\OperationSecurityFacts::class)
        ->args([
            \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Action\ActionRegistry::class),
            \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Security\ResourceSecurityRegistry::class)->nullOnInvalid(),
            \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Security\RouteFirewall::class),
            \Symfony\Component\DependencyInjection\Loader\Configurator\service(DataPersisterRegistry::class),
        ]);

    $services->set(\haddowg\JsonApiBundle\OpenApi\Metadata\MountServers::class)
        ->arg('$router', \Symfony\Component\DependencyInjection\Loader\Configurator\service('router')->nullOnInvalid());

    // Custom, non-CRUD actions. The ActionRegistry resolves an
    // ActionDescriptor + its ActionHandlerInterface by the composite key
    // (server, type, scope, path); both its handler service-locator and its
    // descriptor map are filled by the ResourceLocatorPass from the ACTION_TAG
    // services (mirroring the RelationsRegistry's lazy locator). The ActionInvoker
    // drives the per-action concerns (entity resolution, Document hydration +
    // validation, the before/after gates) and is injected — optionally — into the
    // single CrudOperationHandler's CustomActionOperation arm. Its validator and
    // dispatcher are optional, so an app without the Validator bridge / the
    // event-dispatcher still invokes actions (type-checked only / un-hooked).
    $services->set(\haddowg\JsonApiBundle\Action\ActionRegistry::class)
        ->args(['$handlers' => null, '$descriptors' => []]);

    $services->set(\haddowg\JsonApiBundle\Action\ActionInvoker::class)
        ->arg('$validator', \Symfony\Component\DependencyInjection\Loader\Configurator\service(ResourceValidator::class)->nullOnInvalid())
        ->arg('$dispatcher', \Symfony\Component\DependencyInjection\Loader\Configurator\service('event_dispatcher')->nullOnInvalid())
        ->arg('$filterValues', \Symfony\Component\DependencyInjection\Loader\Configurator\service(FilterValueValidator::class)->nullOnInvalid())
        // Doctrine only: notes the relations an input's fillUsing() hooks wrote.
        ->arg('$writtenRelations', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\Doctrine\WrittenRelations::class)->nullOnInvalid())
        ->arg('$txContext', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\WriteTransactionContext::class))
        ->arg('$afterCommit', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\AfterCommit::class))
        ->arg('$beforeCommit', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\BeforeCommitValidation::class))
        ->arg('$requestMeta', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Operation\RequestMetaResolver::class))
        // Narrows the rows an action filter's in-memory walk reaches through a relation to
        // those the related type's provider admits.
        ->arg('$readRouter', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\RelatedReadRouter::class));

    // Exposes an #[AsJsonApiAction(asLink: true)] action, or one a resource links through
    // a declared ActionLink, as a security-aware `links` member on its mount type's
    // resources: a single shared
    // ResourceLinkContributor threaded onto EVERY server's memoized Server (in
    // registerServers), resolving the server per request from `_jsonapi_server` so each
    // server contributes only its own actions. The action map (server → type →
    // resource-scope action descriptors) is filled by the ResourceLocatorPass; the authorization
    // checker is optional (no firewall → a `security`-gated action's link is suppressed;
    // the ResourceSecurityPass fails the build before that can happen).
    $services->set(\haddowg\JsonApiBundle\Action\ActionLinkContributor::class)
        ->arg('$authorizationChecker', \Symfony\Component\DependencyInjection\Loader\Configurator\service('security.authorization_checker')->nullOnInvalid())
        ->arg('$actionsByServerType', []);

    // Resolves a type's id encoder + route {id} pattern from its resource's Id
    // field. The Doctrine provider/persister decode wire ids through it
    // (the SPI stays wire-id; the in-memory provider has no encoder so wire ==
    // storage and is untouched); the route loader reads the route pattern. It
    // resolves through the global ResourceLocator (autowired).
    // Each server's resource classes are filled in by the ResourceLocatorPass.
    $services->set(IdEncoderResolver::class)
        ->arg('$classesByServer', []);

    // --- Operations + data providers -----------------------------------------

    // The stateless factory that owns the related-collection vocabulary merge (the
    // resource⊕relation⊕pivot filter/sort assembly), the 3-tier per-relation
    // paginator chain, and the CollectionCriteria assembly — shared by the
    // related-collection endpoint (the handler) and its include/linkage windowing
    // twin (RelationshipWindowBatcher), so the logic lives once.
    // Autowired into both.
    $services->set(\haddowg\JsonApiBundle\DataProvider\RelationCriteriaFactory::class)
        ->arg('$readRouter', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\RelatedReadRouter::class));

    // The validator argument is optional: it resolves to the ResourceValidator
    // only when the Symfony Validator bridge is wired (below), else null. The
    // dispatcher fires the per-operation lifecycle events; it is
    // optional too, so the handler is a no-op for hooks when symfony/event-dispatcher
    // is absent.
    $services->set(\haddowg\JsonApiBundle\Operation\DocumentMetaResolver::class);

    // The declared request and resource object meta of each write, read once per server,
    // type and context; the handler validates writes against it and the warmer reads it.
    $services->set(\haddowg\JsonApiBundle\Operation\RequestMetaResolver::class);

    $services->set(CrudOperationHandler::class)
        ->arg('$documentMeta', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Operation\DocumentMetaResolver::class))
        ->arg('$requestMeta', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Operation\RequestMetaResolver::class))
        ->arg('$debug', '%kernel.debug%')
        ->arg('$validator', \Symfony\Component\DependencyInjection\Loader\Configurator\service(ResourceValidator::class)->nullOnInvalid())
        ->arg('$dispatcher', \Symfony\Component\DependencyInjection\Loader\Configurator\service('event_dispatcher')->nullOnInvalid())
        // Optional too: resolves to the FilterValueValidator only when the Symfony
        // Validator bridge is wired (below), else null — a constrained filter is
        // then inert, matching how the resource validator degrades (docs/data-layer.md).
        ->arg('$filterValues', \Symfony\Component\DependencyInjection\Loader\Configurator\service(FilterValueValidator::class)->nullOnInvalid())
        // The Relationship Queries profile window seam: the
        // per-request pagination holder threaded into the memoized Server (in
        // loadExtension) and a batcher that windows each rendered to-many relation
        // to page 1 of its relatedQuery-ordered/filtered set. Both autowired and
        // always present (the profile parse is gated on negotiation per request).
        ->arg('$windowBatcher', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\RelationshipWindowBatcher::class))
        ->arg('$relationshipPagination', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipPagination::class))
        // The per-request relationship-LINKAGE holder: the batcher
        // supplies a windowed to-many's page-1 linkage out-of-band through this holder
        // instead of writing it onto the parent property, so a column-sharing bystander
        // relation renders its own membership.
        ->arg('$relationshipLinkage', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipLinkage::class))
        // The provider-agnostic include batcher: batch eager-loads a
        // read's effective ?include tree one query per level through the
        // fetchRelatedCollectionBatch SPI, for every batching provider (Doctrine AND
        // in-memory). Always wired; a relation/provider that cannot batch falls to lazy.
        ->arg('$includeBatcher', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\RelatedIncludeBatcher::class))
        ->arg('$readRouter', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\RelatedReadRouter::class))
        // Bound to each operation's server so storage decodes ids with the encoder of
        // the class that server serves.
        ->arg('$idEncoders', \Symfony\Component\DependencyInjection\Loader\Configurator\service(IdEncoderResolver::class))
        // The custom-action invoker: the optional collaborator the
        // CustomActionOperation arm delegates to. Always wired in the bundle (a null
        // would 404 every action); an app with no actions simply registers none.
        ->arg('$actions', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Action\ActionInvoker::class))
        // The per-request write-transaction context (the Atomic Operations seam):
        // on the single-op path it stays inactive, so each After* hook fires inline
        // exactly as today; the Atomic Operations executor activates it for a batch so
        // the After* hooks defer to post-commit. Always wired.
        ->arg('$txContext', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\WriteTransactionContext::class))
        // The router the Atomic Operations executor matches an `href`-targeted
        // operation against (the same defaults the TargetResolver reads on a direct
        // call). Optional — a programmatic handler without it refuses atomic batches.
        ->arg('$router', \Symfony\Component\DependencyInjection\Loader\Configurator\service('router')->nullOnInvalid())
        // Optional PSR logger, threaded into the per-batch AtomicLoopBackend: a
        // deferred After* hook that throws AFTER an atomic batch durably commits is
        // logged (best-effort) instead of failing the committed batch.
        ->arg('$logger', \Symfony\Component\DependencyInjection\Loader\Configurator\service('logger')->nullOnInvalid())
        // The per-operation output timezone holder, set from the
        // operation's Server so pivot meta renders in the server's zone.
        ->arg('$outputTimezone', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Serializer\RequestScopedOutputTimezone::class))
        // Runs the callbacks registered during a write once it commits.
        ->arg('$afterCommit', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\AfterCommit::class))
        // Checks the entities each write collected before it commits.
        ->arg('$beforeCommit', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\BeforeCommitValidation::class))
        // Doctrine only: the load-state predicate reads which relations a hook wrote.
        ->arg('$writtenRelations', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\Doctrine\WrittenRelations::class)->nullOnInvalid());

    // The per-request write-transaction context + post-commit-hook queue the Atomic
    // Operations executor drives (the next slice). It is DORMANT on the single-op
    // write path — inactive by default, so the CrudOperationHandler fires its After*
    // hooks inline — and is reset between requests in a long-lived container
    // (ResetInterface, auto-tagged kernel.reset). Shared (one instance per request).
    $services->set(\haddowg\JsonApiBundle\DataPersister\WriteTransactionContext::class);

    // The callbacks an application registers to run once the current write commits. Each
    // write opens a scope on it, an Atomic Operations batch one around all of its writes,
    // and a callback that throws is logged. Reset between requests (kernel.reset).
    $services->set(\haddowg\JsonApiBundle\DataPersister\AfterCommit::class)
        ->arg('$logger', \Symfony\Component\DependencyInjection\Loader\Configurator\service('logger')->nullOnInvalid());

    // The entities each write checks before it commits, collected per request and reset
    // between requests (kernel.reset). It flushes the default EntityManager first when
    // Doctrine holds a transaction open, so the checks read what the write left pending.
    $services->set(\haddowg\JsonApiBundle\DataPersister\BeforeCommitValidation::class)
        ->arg('$dispatcher', \Symfony\Component\DependencyInjection\Loader\Configurator\service('event_dispatcher')->nullOnInvalid())
        ->arg('$entityClassByType', '%haddowg_json_api.entity_class_by_type%')
        ->arg('$entityManager', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Doctrine\ORM\EntityManagerInterface::class)->nullOnInvalid());

    // The ?withCount count seam: a stable per-request holder
    // threaded into the memoized Server (in loadExtension) and a batcher that fills
    // it. The batcher runs once over a read's fetched page and asks the provider for
    // ONE grouped count per ?withCount-named countable relation (no N+1); the holder
    // is the swappable indirection so the immutable Server can render this page's
    // counts. Both autowired.
    // Routes each relation's document reads (includes, linkage, counts, the window)
    // to the provider whose reads match the related endpoint.
    $services->set(\haddowg\JsonApiBundle\DataProvider\RelatedReadRouter::class);
    $services->set(\haddowg\JsonApiBundle\DataProvider\ScopedLinkageGuard::class);
    $services->set(\haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipCount::class);
    $services->set(\haddowg\JsonApiBundle\DataProvider\RelationCountBatcher::class);

    // The output timezone of the server handling the current operation: the handler sets it per
    // operation so the Doctrine provider can render
    // pivot DateTime values in the server's zone. Reset between requests (kernel.reset).
    $services->set(\haddowg\JsonApiBundle\Serializer\RequestScopedOutputTimezone::class);

    // The Relationship Queries profile window seam: a stable
    // per-request holder threaded into the memoized Server (in loadExtension) and a
    // batcher that fills it. The batcher windows each rendered to-many relation of a
    // read's fetched page to page 1 of its relatedQuery-ordered/filtered set (writing
    // that page back onto each parent so the linkage IS page 1); the holder is the
    // swappable indirection so the immutable Server can render this request's pages.
    // Both autowired.
    $services->set(\haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipPagination::class);
    // The Relationship Queries profile LINKAGE seam: a stable
    // per-request holder threaded into the memoized Server (in loadExtension), through
    // which the batcher supplies a windowed to-many's page-1 linkage data WITHOUT
    // writing it onto the parent property — so a relation sharing the backing column
    // renders its own membership rather than the windowed sibling's filtered page.
    $services->set(\haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipLinkage::class)
        // Supplies a to-one target the caller may not read as none.
        ->args([
            '$rows' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Security\ReadableRows::class)->nullOnInvalid(),
        ]);
    $services->set(\haddowg\JsonApiBundle\DataProvider\RelationshipWindowBatcher::class)
        // The optional filter-value validator: resolves to the FilterValueValidator
        // only when the Symfony Validator bridge is wired, else null — so a mistyped
        // relatedQuery filter value on the include/linkage path is the endpoint's same
        // 400, and a constrained filter is inert without the validator, exactly as the
        // handler degrades.
        ->arg('$filterValues', \Symfony\Component\DependencyInjection\Loader\Configurator\service(FilterValueValidator::class)->nullOnInvalid());

    // The include batcher: a provider-agnostic orchestrator that
    // batch eager-loads a read's effective ?include tree one query per level through
    // the fetchRelatedCollectionBatch SPI (the successor to the Doctrine-only
    // IncludePreloader + shipmonk/doctrine-entity-preloader, now dissolved). Autowired
    // from the DataProviderRegistry, TypeMetadataResolver and ServerProvider; it carries
    // the disable() seam the conformance witness toggles to prove byte-identical output.
    // Which types of an identifiedBy() MorphTo or MorphToMany need loading before their pairs render.
    $services->set(\haddowg\JsonApiBundle\DataProvider\IdentifiedTargetGuard::class);
    $services->set(\haddowg\JsonApiBundle\DataProvider\RelatedIncludeBatcher::class);

    // The built-in subscriber that routes each lifecycle event to the resource's
    // overridable hook method (ResourceLifecycleHooksInterface), making the
    // per-type resource methods sugar over the events. It is an
    // EventSubscriberInterface, so framework-bundle autoconfigures it as a
    // kernel.event_subscriber.
    $services->set(\haddowg\JsonApiBundle\EventListener\ResourceHookSubscriber::class);

    // Validates a delete's meta-only body on BeforeDeleteEvent between the security gate
    // and the hook listeners, so a refused caller gets its 403 before a 422.
    $services->set(\haddowg\JsonApiBundle\EventListener\DeleteMetaSubscriber::class);

    // Core's stateless verb x target-shape dispatch factory; autowired into the
    // RequestListener so the bundle reuses core's operation-construction decision.
    $services->set(\haddowg\JsonApi\Operation\OperationFactory::class);

    $services->set(TargetResolver::class);

    // Resolves a singleton route's id for the caller, with the signed-in user when
    // symfony/security-core is installed.
    $services->set(\haddowg\JsonApiBundle\Operation\SingletonIdResolver::class)
        ->arg('$tokenStorage', \Symfony\Component\DependencyInjection\Loader\Configurator\service('security.token_storage')->nullOnInvalid());

    $services->set(DataProviderRegistry::class)
        ->args([
            '$providers' => \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(JsonApiBundle::DATA_PROVIDER_TAG),
        ]);

    $services->set(DataPersisterRegistry::class)
        ->args([
            '$persisters' => \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(JsonApiBundle::DATA_PERSISTER_TAG),
        ]);

    // --- Routing + controller -------------------------------------------------

    $services->set(JsonApiRouteLoader::class)
        ->arg('$idEncoders', \Symfony\Component\DependencyInjection\Loader\Configurator\service(IdEncoderResolver::class))
        // The Atomic Operations endpoint (opt-in, default off): when enabled the loader
        // emits one POST {path} route per server carrying _jsonapi_atomic=true (and NO
        // _jsonapi_type), which the RequestListener branches on to run the batch.
        ->arg('$atomicEnabled', '%haddowg_json_api.atomic_operations.enabled%')
        ->arg('$atomicPath', '%haddowg_json_api.atomic_operations.path%')
        ->tag('routing.loader');

    // Records each server's import prefix on its routes once the whole route
    // collection is loaded. Dropped when FrameworkBundle's router
    // isn't installed.
    $services->set(MountRecordingLoader::class)
        ->decorate('routing.loader', invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
        ->args([\Symfony\Component\DependencyInjection\Loader\Configurator\service('.inner')]);

    // The pass-through controller every generated route resolves to; the
    // RequestListener has already produced the response VO it returns.
    $services->set(JsonApiController::class)
        ->public()
        ->tag('controller.service_arguments');

    // --- Kernel listeners -----------------------------------------------------

    // RequestListener runs after Symfony's RouterListener (priority 32) so route
    // defaults (_jsonapi_type/_jsonapi_server) are populated first, AND after the
    // Security Firewall (priority 8) so an authenticated token is in the token
    // storage before the listener dispatches the operation — the declarative
    // authorization layer evaluates is_granted() at the lifecycle
    // hooks the dispatch fires, so the firewall must have authenticated first.
    // Priority 4 keeps it after the firewall but well before the controller is
    // resolved. Its schema validator is null unless json_api.schema_validation
    // registered the optional opis DocumentValidator.
    $services->set(RequestListener::class)
        ->arg('$schemaValidator', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApi\Validation\DocumentValidator::class)->nullOnInvalid())
        ->arg('$atomicPath', '%haddowg_json_api.atomic_operations.path%')
        ->arg('$debug', '%kernel.debug%')
        ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onKernelRequest', 'priority' => 4]);

    // Runs right after the RouterListener (priority 32) so the `relationship` route
    // attribute holds the relation's name, not its URI segment, for everything after.
    $services->set(\haddowg\JsonApiBundle\EventListener\RelationshipSegmentListener::class)
        ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onKernelRequest', 'priority' => 31]);

    $services->set(ViewListener::class)
        ->arg('$documentMeta', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Operation\DocumentMetaResolver::class))
        ->arg('$debug', '%kernel.debug%')
        ->tag('kernel.event_listener', ['event' => 'kernel.view', 'method' => 'onKernelView']);

    // The route-scoped kernel.response listener that emits the declarative cache
    // + deprecation/sunset (RFC 8594) headers a resource declares
    // via #[AsJsonApiResource(cacheHeaders/deprecation/sunset)] or the global
    // json_api.defaults. It runs on kernel.response so the final
    // Response (data or error) is in hand and its status distinguishes a successful
    // read (cacheable) from an error (never cached). The ResponseHeadersRegistry is
    // registered in loadExtension (seeded with the global defaults; its per-type map
    // filled by the ResponseHeadersPass).
    $services->set(\haddowg\JsonApiBundle\EventListener\ResponseHeadersListener::class)
        ->args([
            '$registry' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Http\ResponseHeadersRegistry::class),
            '$targetResolver' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(TargetResolver::class),
            '$actions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Action\ActionRegistry::class),
        ])
        ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'onKernelResponse']);

    // The exception listener owns JSON:API-route errors; high priority so it wins
    // over framework error handling on those routes.
    $services->set(ExceptionListener::class)
        ->args([
            '$servers' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(ServerProvider::class),
            '$psrHttpFactory' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory::class),
            '$httpFoundationFactory' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory::class),
            '$debug' => '%kernel.debug%',
            '$logger' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('logger')->nullOnInvalid(),
            // The application-extensible exception → JSON:API-error mappers, priority-ordered
            // (mirrors how DOCTRINE_EXTENSION_TAG is
            // injected). Consulted only for a throwable that is NOT a core
            // JsonApiExceptionInterface; the config-driven ConfiguredExceptionMapper
            // (registered in loadExtension) sits at the low -1000 fallback priority,
            // so an app mapper (default 0) is consulted before the config map.
            '$mappers' => \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(JsonApiBundle::EXCEPTION_MAPPER_TAG),
            // Optional Symfony Security collaborators (present only with
            // symfony/security-core), so an AccessDeniedException maps to 401 when
            // unauthenticated / 403 when authenticated-but-denied.
            '$tokenStorage' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('security.token_storage')->nullOnInvalid(),
            '$trustResolver' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('security.authentication.trust_resolver')->nullOnInvalid(),
            // Tells a 405 on a JSON:API path from one elsewhere.
            '$router' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('router')->nullOnInvalid(),
            '$firewallMap' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('security.firewall.map')->nullOnInvalid(),
            // Present on a Doctrine application that maps an entity.
            '$appliedExtensions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\Doctrine\AppliedExtensions::class)->nullOnInvalid(),
        ])
        ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onKernelException', 'priority' => 128])
        // Below Security's firewall listener (1) so the entry point runs first, above
        // Symfony's ErrorListener (-128) so a JSON:API route never gets its error page.
        ->tag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'onKernelExceptionAfterFirewall', 'priority' => -64])
        ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'onKernelResponse']);

    // --- Doctrine reference provider (only when doctrine/orm is installed) -----

    // interface_exists, not class_exists: EntityManagerInterface is an interface.
    // The DoctrineEntityMapPass removes this definition again when no resource
    // maps an entity, so non-Doctrine applications never reference the (absent)
    // EntityManagerInterface service.
    if (\interface_exists(\Doctrine\ORM\EntityManagerInterface::class)) {
        // priority -128: the reference provider is always the *fallback* — it
        // supports every entity-mapped type, so an application provider at the
        // default priority (0) shadows it for the types it supports without any
        // priority configuration.
        // Resolves a belongsToMany pivot relation's Doctrine association entity
        // (auto-detected from metadata, or its through() override) for the
        // provider's single-DQL pivot-collection fetch.
        $services->set(\haddowg\JsonApiBundle\DataProvider\Doctrine\PivotAssociationResolver::class)
            ->args([
                '$entityManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Doctrine\ORM\EntityManagerInterface::class),
            ]);

        $services->set(DoctrineDataProvider::class)
            ->args([
                '$entityManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Doctrine\ORM\EntityManagerInterface::class),
                '$entityClassByType' => [],
                '$idEncoders' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(IdEncoderResolver::class),
                '$extensions' => \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(JsonApiBundle::DOCTRINE_EXTENSION_TAG),
                '$pivotAssociations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\Doctrine\PivotAssociationResolver::class),
                // Whether the windowed-include batch runs the bounded ROW_NUMBER/COUNT
                // OVER native query (true, the default) or the per-parent bounded
                // fallback (false) — json_api.doctrine.window_functions. Defaulted true so a
                // provider wired outside the extension
                // (a plain service test) keeps the native path.
                '$windowFunctions' => '%haddowg_json_api.doctrine.window_functions%',
                // Author arms for custom FilterInterface / SortInterface types: each
                // autoconfigured arm pushes one custom value object down to DQL before
                // the handler raises UnsupportedFilter/UnsupportedSort (core docs/adapters.md).
                '$filterArms' => \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(JsonApiBundle::DOCTRINE_FILTER_ARM_TAG),
                '$sortArms' => \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(JsonApiBundle::DOCTRINE_SORT_ARM_TAG),
                // The current server's output zone, so rendered pivot DateTime values
                // follow it the way attributes do.
                '$outputTimezone' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Serializer\RequestScopedOutputTimezone::class),
                '$appliedExtensions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\Doctrine\AppliedExtensions::class),
            ])
            ->tag(JsonApiBundle::DATA_PROVIDER_TAG, ['priority' => -128]);

        // The query extensions applied during the request, which the exception listener
        // names when Doctrine refuses an alias defined twice in one query.
        $services->set(\haddowg\JsonApiBundle\DataProvider\Doctrine\AppliedExtensions::class)
            ->tag('kernel.reset', ['method' => 'reset']);

        // The write twin, same -128 fallback. Both $entityClassByType arguments
        // are filled by the DoctrineEntityMapPass (which also removes both
        // definitions when no resource maps an entity).
        $services->set(DoctrineDataPersister::class)
            ->args([
                '$entityManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Doctrine\ORM\EntityManagerInterface::class),
                '$entityClassByType' => [],
                '$idEncoders' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(IdEncoderResolver::class),
                // Resolves a belongsToMany pivot relation's association entity for the
                // writable-pivot association-entity diff (upsert / reorder / remove).
                '$pivotAssociations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\Doctrine\PivotAssociationResolver::class),
                '$writtenRelations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\Doctrine\WrittenRelations::class),
            ])
            ->tag(JsonApiBundle::DATA_PERSISTER_TAG, ['priority' => -128]);

        // The pivot and computed relations the request wrote, which the load-state predicate
        // reads so a write's response renders the linkage it set. Reset between requests.
        $services->set(\haddowg\JsonApiBundle\DataPersister\Doctrine\WrittenRelations::class)
            ->tag('kernel.reset', ['method' => 'reset']);

        // The storage-aware relationship load-state predicate, threaded into each
        // per-server Server by its ServerFactory (registered in loadExtension) via
        // core's withRelationshipLoadState injector. It reads a managed entity's
        // Doctrine metadata to answer — for
        // a relation that opted into dataOnlyWhenLoaded — whether a to-many
        // association is an initialised PersistentCollection (without iterating
        // it); to-one is always loaded (a lazy proxy carries its id). The
        // DoctrineEntityMapPass removes it alongside the provider/persister when no
        // resource maps an entity.
        $services->set(\haddowg\JsonApiBundle\Serializer\Doctrine\DoctrineRelationshipLoadState::class)
            ->args([
                '$entityManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Doctrine\ORM\EntityManagerInterface::class),
                '$writtenRelations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataPersister\Doctrine\WrittenRelations::class),
            ]);

        // Core's storage cast for each server: a number written to a `decimal` column
        // goes in as the decimal string Doctrine reads the column as. Removed with the
        // provider/persister when no resource maps an entity.
        $services->set(\haddowg\JsonApiBundle\DataPersister\Doctrine\DoctrineDecimalStorageCast::class)
            ->args([
                '$entityManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Doctrine\ORM\EntityManagerInterface::class),
            ]);

        // The Doctrine half of the build-time servability guard family (the
        // storage-aware twin of the ServableResourceWarmer / EagerLoadWarmer): at
        // cache:warmup it asserts every entity-mapped type's sortable/filterable
        // columns resolve to a real Doctrine field/association, and every pivot
        // belongsToMany resolves its association entity — so a computed() sortable
        // field or an unresolvable pivot fails the BUILD, not a runtime 500 / first
        // write. NOT optional. The $entityClassByType argument is filled by the
        // DoctrineEntityMapPass, which also removes this definition when the map is
        // empty (no resource maps an entity).
        $services->set(\haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineServableWarmer::class)
            ->args([
                '$entityManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\Doctrine\ORM\EntityManagerInterface::class),
                '$entityClassByType' => [],
                '$servers' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(ServerProvider::class),
                '$descriptors' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Server\RouteDescriptorRegistry::class),
                '$typeMetadata' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(TypeMetadataResolver::class),
                '$pivotAssociations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\Doctrine\PivotAssociationResolver::class),
                '$serverNames' => '%haddowg_json_api.servers%',
                '$idEncoders' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(IdEncoderResolver::class),
                '$providers' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\DataProvider\DataProviderRegistry::class),
                '$actions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApiBundle\Action\ActionRegistry::class)->nullOnInvalid(),
                '$logger' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('logger')->nullOnInvalid(),
            ])
            ->tag('kernel.cache_warmer');
    }

    // --- Symfony Validator bridge (only when symfony/validator is installed) ---

    // symfony/validator is a `suggest` dependency: without it the bridge stays
    // absent and the CrudOperationHandler's optional validator is null, so writes
    // are checked for their JSON types alone. With it, the ResourceValidator translates each resource's
    // declared constraints to Symfony rules and renders violations as 422s.
    // Core's JSON type check runs on every write whether or not symfony/validator is
    // installed; without it, this checker refuses a value of the wrong type with the
    // same 422 and only the declared constraint rules go unchecked.
    $services->set(JsonPointerBuilder::class);
    $services->set(\haddowg\JsonApiBundle\Validation\WireTypeValidator::class);

    if (\interface_exists(\Symfony\Component\Validator\Validator\ValidatorInterface::class)) {

        // Applications register translators for their own constraint VOs by tagging
        // a ConstraintTranslatorInterface; the translator consults them for anything
        // outside the built-in vocabulary.
        $services->set(ConstraintTranslator::class)
            ->arg('$extensionTranslators', \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(JsonApiBundle::CONSTRAINT_TRANSLATOR_TAG));

        // The core opis value-validator backs the Shape composite-schema constraint
        // (raw oneOf/anyOf/allOf member schemas no Symfony rule can translate). opis is
        // a `suggest` dependency, so it is registered only when opis/json-schema is
        // installed and injected ->nullOnInvalid() otherwise — a Shape then documents
        // its OpenAPI shape but is not value-validated, independent of the optional
        // structural linter's `json_api.schema_validation` toggle.
        if (\class_exists(\Opis\JsonSchema\Validator::class)) {
            $services->set(\haddowg\JsonApi\Validation\SchemaValueValidator::class);
        }

        $services->set(ResourceValidator::class)
            ->arg('$schemaValues', \Symfony\Component\DependencyInjection\Loader\Configurator\service(\haddowg\JsonApi\Validation\SchemaValueValidator::class)->nullOnInvalid());

        // The filter-value twin of the ResourceValidator: validates client-supplied
        // filter[<key>] values against the value constraints a filter declares,
        // turning a mistyped value into a clean 400 before it reaches the provider
        // (docs/data-layer.md). Reuses the same ConstraintTranslator bridge, so the filter
        // shortcuts need no new translator cases.
        $services->set(FilterValueValidator::class);
    }
};
