<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Server;

use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQueryInterface;
use haddowg\JsonApi\OpenApi\Metadata\ActionDeclarations;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\ProjectedTypes;
use haddowg\JsonApi\OpenApi\RelatedTypeNotRegistered;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\DocumentMetaMisdeclared;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\DefaultSortedRelationInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoresIdentifiersInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\RelationHop;
use haddowg\JsonApi\Resource\Filter\ThroughPathResolver;
use haddowg\JsonApi\Resource\Filter\WhereGroup;
use haddowg\JsonApi\Resource\MetaContext;
use haddowg\JsonApi\Resource\RequestMetaContext;
use haddowg\JsonApi\Resource\Sort\KeysetSortInterface;
use haddowg\JsonApi\Resource\Sort\QueryKeysetSortInterface;
use haddowg\JsonApi\Resource\Sort\RelationSorts;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortFamilyInterface;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Resource\Sort\SortMatcher;
use haddowg\JsonApi\Serializer\RelationFilterDefaultsValidator;
use haddowg\JsonApi\Serializer\RelationForeignKeyValidator;
use haddowg\JsonApi\Serializer\RelationInverseValidator;
use haddowg\JsonApi\Serializer\RelationOrderValidator;
use haddowg\JsonApiBundle\Action\ActionDescriptor;
use haddowg\JsonApiBundle\Action\ActionRegistry;
use haddowg\JsonApiBundle\Action\ActionScope;
use haddowg\JsonApiBundle\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiBundle\DataPersister\TransactionalDataPersisterInterface;
use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\DataProvider\Doctrine\AppliesToQueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineDataProvider;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineFilterHandler;
use haddowg\JsonApiBundle\DataProvider\Doctrine\Filter\WhereHasMatching;
use haddowg\JsonApiBundle\DataProvider\Doctrine\OrdersQueryBuilder;
use haddowg\JsonApiBundle\DataProvider\KeysCursorSortsInterface;
use haddowg\JsonApiBundle\DataProvider\PivotAwareProviderInterface;
use haddowg\JsonApiBundle\DataProvider\PivotFields;
use haddowg\JsonApiBundle\DataProvider\PivotRowRelationRouter;
use haddowg\JsonApiBundle\DataProvider\ReadsByForeignKeyInterface;
use haddowg\JsonApiBundle\DataProvider\RelatedReadRouter;
use haddowg\JsonApiBundle\DataProvider\RelationCriteriaFactory;
use haddowg\JsonApiBundle\Hook\NamesParentsToValidateInterface;
use haddowg\JsonApiBundle\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiBundle\OpenApi\Metadata\ActionMetadata;
use haddowg\JsonApiBundle\OpenApi\Metadata\MetadataSource;
use haddowg\JsonApiBundle\Operation\DocumentMetaResolver;
use haddowg\JsonApiBundle\Operation\Operation;
use haddowg\JsonApiBundle\Operation\RequestMetaResolver;
use haddowg\JsonApiBundle\Security\UnenforceableSecurityException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * Asserts at `cache:warmup` that every registered type is actually **servable** —
 * that the capabilities its exposed routes require are present — so a
 * configuration mistake fails the BUILD (`cache:clear` / deploy) instead of a
 * runtime 500 (or, worse, a silently malformed response) on the first request.
 *
 * The bundle already fails the build on a bad `on()` eager chain
 * ({@see \haddowg\JsonApiBundle\Serializer\EagerLoadWarmer}); this is the symmetric
 * guard for the rest of the surface. Like that warmer it is **not optional**
 * ({@see isOptional()} returns `false`), so its `\LogicException` propagates out of
 * `cache:warmup` and aborts the deploy. It checks, per `(server, type)`:
 *
 *  - **A read operation needs a {@see \haddowg\JsonApiBundle\DataProvider\DataProviderInterface}.**
 *    Collection/single fetch (and update/delete, which load-then-mutate) cannot run
 *    without a provider that supports the type; the most common cause is a forgotten
 *    `entity:` on `#[AsJsonApiResource]` (the Doctrine provider supports only mapped
 *    types).
 *  - **A write operation needs a {@see \haddowg\JsonApiBundle\DataPersister\DataPersisterInterface}.**
 *    Declaring a hydrator is necessary but not sufficient — the persister commits it.
 *  - **An `AbstractResource` must declare exactly one {@see Id} field.** A missing Id
 *    otherwise serializes every object of the type with `id: ""` on every response
 *    (and in every `?include`), with no boot-time signal.
 *  - **A polymorphic relation's candidate serializers must discriminate by class.**
 *    A polymorphic relation ({@see RelationInterface::relatedTypes()} of two or more
 *    types) resolves its per-member serializer in core's
 *    {@see RelationInterface::resolveSerializer()} by returning the first declared
 *    related type whose `serializer->getType($member) === $type`. The base
 *    {@see AbstractResource::getType()} returns `static::$type` UNCONDITIONALLY, so a
 *    candidate that does NOT override `getType()` becomes a silent catch-all — it
 *    claims members that are not its own and mis-serializes them with no signal. The
 *    guard requires every `AbstractResource` candidate of a polymorphic relation to
 *    override `getType()` (to discriminate by class, e.g. with `instanceof`); a custom
 *    (non-`AbstractResource`) serializer owns its own `getType` and is left to it.
 *  - **A relation's related endpoint must point at a type the server registers.**
 *    `GET /{type}/{id}/{rel}` returns the related type as primary data, so a server
 *    that does not register it has neither a serializer to render the response nor a
 *    field inventory to describe it. Core's {@see ProjectedTypes::relatedOnly()}
 *    reports that set and the OpenAPI projector refuses to build a document while it
 *    is non-empty; this raises the same {@see RelatedTypeNotRegistered} at warmup,
 *    where the message names the configured server rather than its document title.
 *  - **A relation's security expression must be enforceable.** A relation's
 *    `security(read:, mutate:)` lives in its resource's `fields()`, which the
 *    {@see \haddowg\JsonApiBundle\DependencyInjection\Compiler\ResourceSecurityPass}
 *    cannot read, so the pass hands over what the app lacks to evaluate an expression
 *    and this check fails on any relation declaring one. The
 *    documentation-only `true`/`false` need nothing.
 *  - **A resource's action links must name an action it has.** An
 *    {@see \haddowg\JsonApi\Resource\Link\ActionLink} in `links()` links a
 *    resource-scope custom action of the type. A server without that action leaves the
 *    link out, but a path no server serving the type has would never render, so it fails
 *    here, naming the resource class. Building the links also surfaces
 *    core's own declaration errors: two action links for one path, or a declared link
 *    named like an action link.
 *  - **An action's filters must be ones its type declares.** A collection-scope action
 *    declared with a list of `filters` takes those keys from its mount type. The type's
 *    filters are built by the resource, which the container build cannot construct, so
 *    the keys are checked here, naming the action's handler class.
 *  - **A relation's foreign key must hold the parent's id, and be readable.** A `HasMany`
 *    or `HasOne` declared with a foreign key names a stored field or a to-one relation
 *    to the parent's type on its related type, which core's
 *    {@see RelationForeignKeyValidator} checks, and the provider serving the related
 *    type must read through one ({@see ReadsByForeignKeyInterface}).
 *  - **A traversal filter's path must resolve.** Each declared filter, the relation-scoped
 *    ones included, resolves through core's {@see ThroughPathResolver} against the type it
 *    runs against, so a path ending on a polymorphic relation fails here. A filter family
 *    builds its filters per request, so it resolves then.
 *  - **A cursor page's sorts must key it.** A collection that may page by cursor, the
 *    type's own or a to-many's related collection, orders the page by keyset, which
 *    takes a {@see SortByField}, a {@see KeysetSortInterface} or a
 *    {@see QueryKeysetSortInterface}, and on a provider that implements
 *    {@see KeysCursorSortsInterface} one it can order by. A sort family resolves its
 *    sorts per request, so it is checked then.
 *  - **Doctrine-only filters and sorts are warned about elsewhere.** A type served by a
 *    provider other than the Doctrine one that declares an `AppliesToQueryBuilder` or
 *    `WhereHasMatching` filter, or an `OrdersQueryBuilder` sort, logs a warning naming
 *    the filter or sort and the type: no other provider applies them, so a request
 *    using one is a `500`. It is a warning rather than a failure because a custom
 *    provider may apply them itself.
 *  - **A before-commit check needs a transaction to roll back.** A type whose resource
 *    implements {@see ValidatesBeforeCommitInterface} or {@see NamesParentsToValidateInterface}
 *    must be written through a {@see TransactionalDataPersisterInterface}, or a failed
 *    check would leave the write stored.
 *
 * Gating is on the per-type operation allow-list, so an embedded-only standalone
 * serializer (no operations) and a relationship-only target (served through its
 * parent's provider) are not false-flagged.
 */
final class ServableResourceWarmer implements CacheWarmerInterface
{
    /**
     * @param list<string> $serverNames           the declared server names (including the implicit `default`)
     * @param list<string> $unenforceableSecurity what the app lacks to evaluate a security expression, empty when it can (set by the ResourceSecurityPass)
     */
    public function __construct(
        private readonly ServerProvider $servers,
        private readonly RouteDescriptorRegistry $descriptors,
        private readonly DataProviderRegistry $providers,
        private readonly DataPersisterRegistry $persisters,
        private readonly TypeMetadataResolver $typeMetadata,
        private readonly MetadataSource $metadata,
        private readonly array $serverNames,
        private readonly array $unenforceableSecurity = [],
        private readonly ?ActionRegistry $actions = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?DocumentMetaResolver $documentMeta = null,
        private readonly ?RequestMetaResolver $requestMeta = null,
    ) {}

    /**
     * Not optional: an unservable configuration MUST fail the build, so the
     * `\LogicException` propagates out of `cache:warmup` rather than surfacing as a
     * runtime 500.
     */
    public function isOptional(): bool
    {
        return false;
    }

    /**
     * @return list<string>
     *
     * @throws \LogicException when a routed type has no provider/persister supporting it,
     *                         an `AbstractResource` does not declare exactly one Id, a
     *                         polymorphic relation has a non-discriminating candidate
     *                         serializer, or a related endpoint points at a type the
     *                         server does not register
     * @throws UnenforceableSecurityException when a relation declares a security expression the app cannot evaluate
     * @throws \LogicException                 when an inverse relation can't be backed by the relation it names, or shows what that one withholds
     * @throws \LogicException                 when a to-many's default read order names a sort it does not accept
     * @throws \LogicException                 when a relation drops the default of a filter its related type doesn't default, or can't drop
     * @throws \LogicException                 when a relation's foreign key holds no parent id, or its related type's provider can't read through one
     * @throws \LogicException                 when a type checked before commit is written through a persister that can't transact
     */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        foreach ($this->serverNames as $serverName) {
            // Every type's inverse relations come before the checks below, since another type's
            // filter may cross one.
            foreach ($this->descriptors->forServer($serverName) as $type => $descriptor) {
                if ($type !== '') {
                    $this->guardServability($type, $descriptor['operations']);
                    $this->guardInverseRelations($serverName, $type);
                }
            }

            foreach (\array_keys($this->descriptors->forServer($serverName)) as $type) {
                if ($type === '') {
                    continue;
                }

                $this->guardExactlyOneId($serverName, $type);
                $this->guardPolymorphicDiscrimination($serverName, $type);
                $this->guardRelationSecurity($serverName, $type);
                $this->guardActionLinks($serverName, $type);
                $this->guardActionFilters($serverName, $type);
                $this->guardRelationOrder($serverName, $type);
                $this->guardFilterPaths($serverName, $type);
                $this->guardDocumentMeta($serverName, $type);
                $this->guardDeclaredMeta($serverName, $type);
                $this->guardCursorSorts($serverName, $type);
                $this->warnDoctrineOnlyCriteria($serverName, $type);
                $this->guardBeforeCommitTransaction($serverName, $type);
            }

            $this->guardRelatedEndpointTargets($serverName);
        }

        // No preloadable class files: a pure build-time guard.
        return [];
    }

    /**
     * Reads every top-level document meta the type and its actions' handlers declare, so a
     * member declared twice, a collection member named after one core writes, or members
     * declared in two places, fails the build.
     *
     * @throws DocumentMetaMisdeclared
     */
    private function guardDocumentMeta(string $serverName, string $type): void
    {
        if ($this->documentMeta === null) {
            return;
        }

        $server = $this->servers->get($serverName);
        foreach ([OperationType::FetchCollection, OperationType::FetchOne, OperationType::Create, OperationType::Update] as $operation) {
            $this->documentMeta->forType($server, $type, $operation);
        }
        $this->documentMeta->forDelete($server, $serverName, $type);

        // An action's handler declaring members for a response that declares its own fails here.
        $actions = $this->actions;
        if ($actions === null) {
            return;
        }
        foreach ($actions->forServerType($serverName, $type) as $action) {
            (new ActionMetadata($action, $actions->documentMetaFor($action)))->responds();
        }
    }

    /**
     * Reads every request, resource object, relationship write and `202` meta the type, its
     * relations and its actions' handlers declare, standalone and inside an Atomic
     * Operations batch, so a member declared twice, a member named `*`, or two
     * `additionalProperties` entries fail the build. A resource that overrides `getMeta()`
     * while declaring its read `resourceMeta()` is refused too, since the declaration covers
     * the object `getMeta()` would add to; and so is an action taking a raw body that
     * declares request meta, since its body carries no JSON:API `meta`.
     *
     * @throws \haddowg\JsonApi\Resource\MetaMisdeclared
     * @throws \LogicException
     */
    private function guardDeclaredMeta(string $serverName, string $type): void
    {
        if ($this->requestMeta === null) {
            return;
        }

        $server = $this->servers->get($serverName);
        foreach ([false, true] as $atomic) {
            foreach ([OperationType::Create, OperationType::Update, OperationType::Delete] as $operation) {
                $this->requestMeta->forWrite($server, $type, RequestMetaContext::forOperation($operation, $atomic));
            }
            foreach ([OperationType::Create, OperationType::Update] as $operation) {
                $this->requestMeta->forResource($server, $type, MetaContext::write($operation, $atomic));
            }
            foreach ($this->typeMetadata->relationsFor($server, $type) as $relation) {
                foreach ($relation->isToMany() ? [Mode::Replace, Mode::Add, Mode::Remove] : [Mode::Replace] as $mode) {
                    $this->requestMeta->forWrite($server, $type, RequestMetaContext::forRelationship($relation->name(), $mode, $atomic));
                    $this->documentMeta?->forRelationshipWrite($server, $type, match ($mode) {
                        Mode::Add => OperationType::AddRelationship,
                        Mode::Remove => OperationType::RemoveRelationship,
                        default => OperationType::UpdateRelationship,
                    }, $relation->name());
                }
                if ($relation instanceof PivotRelationInterface) {
                    $relation->pivotMetaShape();
                }
                if ($relation instanceof \haddowg\JsonApi\Resource\Field\AbstractRelationValue) {
                    $relation->identifierMetaShape();
                }
            }
        }
        foreach ([OperationType::Create, OperationType::Update] as $operation) {
            $this->documentMeta?->forAccepted($server, $type, $operation);
        }

        $read = $this->requestMeta->forResource($server, $type, MetaContext::read());
        $resource = $this->typeMetadata->resourceFor($server, $type);
        if ($resource !== null && !$read->isEmpty() && (new \ReflectionMethod($resource, 'getMeta'))->getDeclaringClass()->getName() !== AbstractResource::class) {
            throw new \LogicException(\sprintf(
                'Resource %s for type "%s" declares resourceMeta() and overrides the deprecated getMeta(). Move what getMeta() returns into resourceMeta(), an AdditionalProperties::make()->extractUsing() entry renders the same members, and remove the getMeta() override.',
                $resource::class,
                $type,
            ));
        }

        $actions = $this->actions;
        if ($actions === null) {
            return;
        }
        foreach ($actions->forServerType($serverName, $type) as $action) {
            $handler = $actions->requestMetaFor($action);
            if ($handler === null) {
                continue;
            }
            foreach ($action->methods as $method) {
                $shape = $this->requestMeta->forAction($handler, $method, \sprintf('"%s" action of type "%s"', $action->path, $type));
                if (!$shape->isEmpty() && $action->input === \haddowg\JsonApiBundle\Action\ActionInput::Raw && $action->accepts === []) {
                    throw new \LogicException(\sprintf(
                        'The "%s" action of type "%s" takes a raw body but declares request meta for %s; a raw body carries no JSON:API meta. Declare none, or take a document.',
                        $action->path,
                        $type,
                        $method,
                    ));
                }
            }
        }
    }

    /**
     * Fails when a type checked before commit, or naming parents to check, is written
     * through a persister that can't transact, so a failed check would have nothing to roll
     * back. A type with no persister is never written directly, so it passes.
     */
    private function guardBeforeCommitTransaction(string $serverName, string $type): void
    {
        $resource = $this->typeMetadata->resourceFor($this->servers->get($serverName), $type);
        if (!$resource instanceof ValidatesBeforeCommitInterface && !$resource instanceof NamesParentsToValidateInterface) {
            return;
        }

        if (!$this->persisters->supportsType($type) || $this->persisters->forType($type) instanceof TransactionalDataPersisterInterface) {
            return;
        }

        throw new \LogicException(\sprintf(
            'The JSON:API type "%s" is checked before commit (%s implements %s), but its persister %s does not implement %s, so a failed check would have nothing to roll back. Back the type with a transactional persister.',
            $type,
            $resource::class,
            $resource instanceof ValidatesBeforeCommitInterface ? 'ValidatesBeforeCommitInterface' : 'NamesParentsToValidateInterface',
            $this->persisters->forType($type)::class,
            TransactionalDataPersisterInterface::class,
        ));
    }

    /**
     * @param list<string> $operations the type's exposed CRUD operation allow-list
     */
    private function guardServability(string $type, array $operations): void
    {
        $needsProvider = \array_intersect(
            [Operation::FetchCollection->value, Operation::FetchOne->value, Operation::Update->value, Operation::Delete->value],
            $operations,
        ) !== [];
        if ($needsProvider && !$this->providers->supportsType($type)) {
            throw new \LogicException(\sprintf(
                'The JSON:API type "%s" exposes a read operation but no DataProvider supports it. '
                . 'Map an entity with #[AsJsonApiResource(entity: ...)], register a DataProviderInterface '
                . 'service for it, or remove its read operations from the allow-list.',
                $type,
            ));
        }

        $needsPersister = \array_intersect(
            [Operation::Create->value, Operation::Update->value, Operation::Delete->value],
            $operations,
        ) !== [];
        if ($needsPersister && !$this->persisters->supportsType($type)) {
            throw new \LogicException(\sprintf(
                'The JSON:API type "%s" exposes a write operation but no DataPersister supports it. '
                . 'Map an entity with #[AsJsonApiResource(entity: ...)], register a DataPersisterInterface '
                . 'service for it, or remove its write operations from the allow-list.',
                $type,
            ));
        }
    }

    private function guardExactlyOneId(string $serverName, string $type): void
    {
        $server = $this->servers->get($serverName);
        if (!$server->hasSerializerFor($type)) {
            return;
        }

        $serializer = $server->serializerFor($type);
        if (!$serializer instanceof AbstractResource) {
            return; // a custom serializer owns its own id; only the field DSL is checked here
        }

        $idFields = \array_filter(
            $serializer->allFields(),
            static fn(\haddowg\JsonApi\Resource\Field\FieldInterface $field): bool => $field instanceof Id,
        );

        if (\count($idFields) !== 1) {
            throw new \LogicException(\sprintf(
                'The JSON:API resource for type "%s" must declare exactly one Id field, found %d. '
                . 'Add Id::make() to its fields().',
                $type,
                \count($idFields),
            ));
        }
    }

    /**
     * Checks each relation declared with `inverseOf()` through core's
     * {@see RelationInverseValidator}, hidden ones included, for a type with a resource and
     * one whose relations a provider declares, and that its owner type's provider can say
     * how it reads link rows. It runs before any check that reads an inverse as bound.
     */
    private function guardInverseRelations(string $serverName, string $type): void
    {
        $server = $this->servers->get($serverName);
        $relations = $this->typeMetadata->allRelationsFor($server, $type);
        (new RelationInverseValidator($server))->validateRelations($type, $relations);
        PivotStorageGuard::checkRelations($this->providers, $type, \array_filter($relations, RelatedReadRouter::isInverse(...)));
    }

    /**
     * Checks each to-many's default read order names sorts it accepts, through core's
     * {@see RelationOrderValidator}, and that a key only a `belongsToMany` pivot field
     * answers is read by a provider that sorts its pivot rows. An identified
     * `MorphToMany` sorts its link rows on every provider. The in-memory provider doesn't query its
     * pivot rows, so a pivot order would otherwise fail every read of the relation, and an order
     * that reaches through the pivot row would be dropped from every read. Each foreign
     * key is checked here too, through core's {@see RelationForeignKeyValidator}, beside
     * the provider that reads through it.
     */
    private function guardRelationOrder(string $serverName, string $type): void
    {
        $server = $this->servers->get($serverName);
        if (!$server->hasSerializerFor($type)) {
            return;
        }

        $serializer = $server->serializerFor($type);
        (new RelationOrderValidator($server))->validate($type, $serializer);
        (new RelationFilterDefaultsValidator($server))->validate($type, $serializer);
        (new RelationForeignKeyValidator($server))->validate($type, $serializer);
        if (!$serializer instanceof AbstractResource) {
            return;
        }

        foreach ($serializer->allFields() as $relation) {
            $foreignKey = $relation instanceof RelationInterface ? ForeignKey::nameOf($relation) : null;
            $relatedType = $relation instanceof RelationInterface ? ($relation->relatedTypes()[0] ?? null) : null;
            if ($foreignKey === null || $relatedType === null || !$this->providers->supportsType($relatedType)) {
                continue;
            }

            $provider = $this->providers->forType($relatedType);
            if (!$provider instanceof ReadsByForeignKeyInterface) {
                throw new \LogicException(\sprintf(
                    'Relation "%s" on resource type "%s" reads through the foreign key "%s", but the %s serving type "%s" can\'t read through one. Implement %s on it.',
                    $relation->name(),
                    $type,
                    $foreignKey,
                    $provider::class,
                    $relatedType,
                    ReadsByForeignKeyInterface::class,
                ));
            }
        }

        // Every member of a rendered pivot linkage carries its stored pivot values, which
        // the related type's provider reads, so one that can't fails the warm-up.
        PivotStorageGuard::check($this->providers, $type, $serializer);

        // A queried relation's closure only ever pages by offset, so neither its own
        // paginator nor the server's fallback may be a cursor one.
        foreach ($serializer->allFields() as $relation) {
            if ($relation instanceof MorphToMany) {
                LinkRowQuery::assertOffsetPaginated($relation, $server->defaultPaginator());
            }
        }

        foreach ($serializer->allFields() as $relation) {
            $notice = $relation instanceof MorphToMany ? LinkRowQuery::inMemoryNotice($relation, $server->defaultPaginator()) : null;
            if ($notice !== null) {
                $this->logger?->notice($notice, ['type' => $type, 'server' => $serverName]);
            }
        }

        foreach ($serializer->allFields() as $relation) {
            $order = $relation instanceof BelongsToMany ? RelationSorts::ownDefault($relation) : [];
            $readsPivotRow = \array_filter($order, static fn(SortDirective $directive): bool => RelationCriteriaFactory::readsPivotRow($directive->sort)) !== [];
            if ($order === [] || (PivotFields::sortsFor($relation) === [] && !$readsPivotRow)) {
                continue;
            }

            $relatedType = $relation->relatedTypes()[0] ?? null;
            if ($relatedType === null || !$this->providers->supportsType($relatedType)) {
                continue;
            }

            $provider = $this->providers->forType($relatedType);
            if ($provider instanceof PivotAwareProviderInterface && $provider->supportsPivot($relatedType, $relation)) {
                continue;
            }

            $vocabulary = SortMatcher::merge($this->typeMetadata->resourceFor($server, $relatedType)?->allSorts() ?? [], $relation->sorts());
            foreach ($order as $directive) {
                if (RelationCriteriaFactory::readsPivotRow($directive->sort)) {
                    throw new \LogicException(\sprintf(
                        'Relation "%s" on resource type "%s" is ordered by "%s", which reaches through its pivot row, but the data provider of "%s" does not read the relation through a pivot query, so it cannot read a pivot row. Order it by a field of "%s", or serve "%s" from a provider that reads pivot rows.',
                        $relation->name(),
                        $type,
                        $directive->sort->key(),
                        $relatedType,
                        $relatedType,
                        $relatedType,
                    ));
                }
                if (!SortMatcher::recognises($vocabulary, $directive->sort->key())) {
                    throw new \LogicException(\sprintf(
                        'Relation "%s" on resource type "%s" is ordered by the pivot field "%s", but the data provider of "%s" does not read the relation through a pivot query, so it cannot order by a pivot field. Order it by a field of "%s", or serve "%s" from a provider that reads pivot rows.',
                        $relation->name(),
                        $type,
                        $directive->sort->key(),
                        $relatedType,
                        $relatedType,
                        $relatedType,
                    ));
                }
            }
        }
    }

    /**
     * Checks every sort a cursor page of `$type`'s collection, or of one of its to-many's
     * related collections, can be ordered by keys that page.
     *
     * @throws \LogicException
     */
    private function guardCursorSorts(string $serverName, string $type): void
    {
        $server = $this->servers->get($serverName);
        $resource = $this->typeMetadata->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        if (self::pagesByCursor($resource->pagination($server->defaultPaginator()))) {
            $this->guardKeyable($type, $resource->allSorts(), \sprintf('The collection of type "%s" on server "%s"', $type, $serverName));
        }

        foreach ($resource->allFields() as $relation) {
            if (!$relation instanceof RelationInterface || !$relation->isToMany()) {
                continue;
            }

            $relatedTypes = $relation->relatedTypes();
            $related = \count($relatedTypes) === 1 ? $this->typeMetadata->resourceFor($server, $relatedTypes[0]) : null;
            if (!self::pagesByCursor(RelationCriteriaFactory::resolvePaginator($relation, $related, $server->defaultPaginator()))) {
                continue;
            }

            $this->guardKeyable(
                $relatedTypes[0] ?? $type,
                RelationSorts::vocabulary($relation, $server),
                \sprintf('The related collection of relation "%s" on type "%s" on server "%s"', $relation->name(), $type, $serverName),
            );
        }
    }

    /**
     * @param list<SortInterface> $sorts
     *
     * @throws \LogicException
     */
    private function guardKeyable(string $type, array $sorts, string $collection): void
    {
        $provider = $this->providers->supportsType($type) ? $this->providers->forType($type) : null;
        foreach ($sorts as $sort) {
            if ($sort instanceof SortFamilyInterface || $sort instanceof SortByField) {
                continue;
            }

            if (!$sort instanceof KeysetSortInterface && !$sort instanceof QueryKeysetSortInterface) {
                throw new \LogicException(\sprintf(
                    '%s pages by cursor, but its sort "%s" (%s) implements neither %s nor %s, so a cursor page cannot be ordered by it. Implement one on the sort, or page the collection by number or offset.',
                    $collection,
                    $sort->key(),
                    $sort::class,
                    KeysetSortInterface::class,
                    QueryKeysetSortInterface::class,
                ));
            }

            if ($provider instanceof KeysCursorSortsInterface && !$provider->keysCursorSort($type, $sort)) {
                throw new \LogicException(\sprintf(
                    '%s pages by cursor, but %s cannot order a cursor page by its sort "%s" (%s). On the Doctrine provider the sort\'s arm must implement DoctrineKeysetSortArmInterface.',
                    $collection,
                    $provider::class,
                    $sort->key(),
                    $sort::class,
                ));
            }
        }
    }

    /**
     * Logs a warning for each Doctrine-only filter or sort `$type` declares, its
     * relations' included, when the provider serving the type they run against is not the
     * Doctrine one: an `AppliesToQueryBuilder` or `WhereHasMatching` filter, at any depth of
     * a group, and an `OrdersQueryBuilder` sort. Another provider raises a `500` for them
     * unless it applies them itself.
     *
     * A relation's run on its related type's provider. An identified `MorphToMany`'s run on
     * its link rows instead, whatever its related types: on `$type`'s provider when the
     * relation declares the rows' fields, else in memory, and a `queriedBy()` closure applies
     * its own. Any other relation to several types takes no query, so it runs none.
     */
    private function warnDoctrineOnlyCriteria(string $serverName, string $type): void
    {
        if ($this->logger === null) {
            return;
        }

        $server = $this->servers->get($serverName);
        $resource = $this->typeMetadata->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        $declared = [[$type, null, [...$resource->allFilters(), ...$resource->allSorts(), ...\array_map(static fn(SortDirective $d): SortInterface => $d->sort, $resource->defaultSort())]]];
        foreach ($resource->allFields() as $relation) {
            if ($relation instanceof MorphToMany && ($relation->storesIdentifiers() || $relation->isQueried())) {
                if (!$relation->isQueried()) {
                    $this->warnDoctrineOnlyLinkRowCriteria($serverName, $type, $relation);
                }

                continue;
            }
            if ($relation instanceof RelationInterface && \count($relation->relatedTypes()) === 1) {
                $declared[] = [$relation->relatedTypes()[0], $relation, [...$relation->allFilters(), ...$relation->sorts(), ...\array_map(static fn(SortDirective $d): SortInterface => $d->sort, $relation instanceof DefaultSortedRelationInterface ? $relation->defaultSort() : [])]];
            }
        }

        foreach ($declared as [$runsOn, $relation, $items]) {
            $provider = $this->providers->supportsType($runsOn) ? $this->providers->forType($runsOn) : null;
            if ($provider === null || $provider instanceof DoctrineDataProvider) {
                continue;
            }

            foreach (self::doctrineOnly($items) as $item) {
                $this->logger->warning(\sprintf(
                    'The %s "%s" (%s) of %s runs only on the Doctrine provider, but type "%s" is served by %s, so a request using it is a 500 unless that provider applies it itself.',
                    $item instanceof SortInterface ? 'sort' : 'filter',
                    $item->key(),
                    $item::class,
                    $relation !== null ? \sprintf('relation "%s" on type "%s"', $relation->name(), $type) : \sprintf('type "%s"', $type),
                    $runsOn,
                    $provider::class,
                ), ['type' => $type, 'server' => $serverName]);
            }
        }
    }

    /**
     * Logs a warning for each Doctrine-only filter or sort an identified `MorphToMany` of
     * `$type` runs on its link rows somewhere the Doctrine provider doesn't query them. Its
     * endpoints filter and sort the rows through `$type`'s provider when the relation declares
     * their fields, else in memory. The first page that renders with a parent is sorted in
     * memory by the relation's default order, unless the relation pages only by cursor.
     */
    private function warnDoctrineOnlyLinkRowCriteria(string $serverName, string $type, MorphToMany $relation): void
    {
        if ($this->logger === null) {
            return;
        }

        $provider = $this->providers->supportsType($type) ? $this->providers->forType($type) : null;
        $rows = $relation->linkRowFields() !== null && $provider instanceof LinkRowQueryInterface ? $provider : null;
        $byCursor = $relation->pagination($this->servers->get($serverName)->defaultPaginator()) instanceof CursorPaginator;

        $queried = self::doctrineOnly([...LinkRowQuery::filters($relation), ...LinkRowQuery::sorts($relation)]);
        $defaults = self::doctrineOnly(\array_map(static fn(SortDirective $directive): SortInterface => $directive->sort, RelationSorts::ownDefault($relation)));
        foreach ([...$queried, ...$defaults] as $item) {
            $where = match (true) {
                $rows === null => 'its link rows are filtered and sorted in memory, so a request using it is a 500',
                !$rows instanceof DoctrineDataProvider => \sprintf('its link rows are queried by %s, so a request using it is a 500 unless that provider applies it itself', $rows::class),
                !$byCursor && \in_array($item, $defaults, true) => 'the first page it renders with a parent is sorted in memory, so rendering one is a 500',
                default => null,
            };
            if ($where === null) {
                continue;
            }

            $this->logger->warning(\sprintf(
                'The %s "%s" (%s) of relation "%s" on type "%s" runs only on the Doctrine provider, but %s.',
                $item instanceof SortInterface ? 'sort' : 'filter',
                $item->key(),
                $item::class,
                $relation->name(),
                $type,
                $where,
            ), ['type' => $type, 'server' => $serverName]);
        }
    }

    /**
     * The Doctrine-only filters and sorts among `$items`, a group's children included.
     *
     * @param list<FilterInterface|SortInterface> $items
     *
     * @return list<FilterInterface|SortInterface>
     */
    private static function doctrineOnly(array $items): array
    {
        $found = [];
        foreach ($items as $item) {
            if ($item instanceof WhereGroup) {
                \array_push($found, ...self::doctrineOnly($item->children));
            } elseif ($item instanceof AppliesToQueryBuilder || $item instanceof WhereHasMatching || $item instanceof OrdersQueryBuilder) {
                $found[] = $item;
            }
        }

        return $found;
    }

    private static function pagesByCursor(?PaginatorInterface $paginator): bool
    {
        if ($paginator instanceof MultiPaginator) {
            foreach ($paginator->children() as $child) {
                if (self::pagesByCursor($child)) {
                    return true;
                }
            }

            return false;
        }

        return $paginator instanceof CursorPaginator;
    }

    /**
     * Builds the resource's links, so a duplicate or clashing declaration fails here, and
     * checks each declared action link names a resource-scope action of `$type` on some
     * server that serves the type. A server without the action leaves the link out, so
     * only a path no server has fails.
     */
    private function guardActionLinks(string $serverName, string $type): void
    {
        $server = $this->servers->get($serverName);
        if (!$server->hasResourceFor($type)) {
            return;
        }

        $resource = $server->resourceFor($type);
        $resource->allLinks();
        foreach ($resource->allActionLinks() as $link) {
            foreach ($this->serverNames as $candidate) {
                if (isset($this->descriptors->forServer($candidate)[$type])
                    && $this->actions?->descriptorFor($candidate, $type, ActionScope::Resource, $link->path) !== null) {
                    continue 2;
                }
            }

            throw new \LogicException(\sprintf(
                'The JSON:API resource %s declares an action link for "%s", but no server serving type "%s" has a '
                . 'resource-scope action with that path. Declare #[AsJsonApiAction(type: \'%s\', path: \'%s\')], '
                . 'or remove the action link.',
                $resource::class,
                $link->path,
                $type,
                $type,
                $link->path,
            ));
        }
    }

    /**
     * Resolves the type's declared filters against its fields, and each monomorphic
     * relation's filters against the related type's, so a path that cannot resolve, such
     * as one ending on a polymorphic relation, fails the build instead of the first
     * request that names it.
     */
    private function guardFilterPaths(string $serverName, string $type): void
    {
        $server = $this->servers->get($serverName);
        $resource = $this->typeMetadata->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        $paths = ThroughPathResolver::forResolver($server, new PivotRowRelationRouter($this->providers));
        try {
            self::guardMatchingAcrossInverse($resource->allFilters(), $resource->allFields());
            $paths->resolveAll($resource->allFilters(), $resource->allFields(), null, $type);
            foreach ($resource->allFields() as $relation) {
                if (!$relation instanceof RelationInterface || \count($relation->relatedTypes()) !== 1) {
                    continue;
                }

                $related = $this->typeMetadata->resourceFor($server, $relation->relatedTypes()[0]);
                if ($related !== null) {
                    self::guardPivotRowFilters($relation, $related);
                    self::guardMatchingAcrossInverse($relation->allFilters(), $related->allFields());
                    $paths->resolveAll($relation->allFilters(), $related->allFields(), new RelationHop($relation, $type, $relation->column() ?? $relation->name()), $related::$type);
                }
            }
        } catch (\LogicException $e) {
            throw new \LogicException(\sprintf('The JSON:API resource for type "%s" on server "%s" declares a filter that cannot run: %s', $type, $serverName, $e->getMessage()), 0, $e);
        }

        try {
            self::resolveSorts($paths, [...$resource->allSorts(), ...\array_map(static fn(SortDirective $directive): SortInterface => $directive->sort, $resource->defaultSort())], $resource->allFields(), null, $type);
            foreach ($resource->allFields() as $relation) {
                if (!$relation instanceof RelationInterface || \count($relation->relatedTypes()) !== 1) {
                    continue;
                }

                $related = $this->typeMetadata->resourceFor($server, $relation->relatedTypes()[0]);
                if ($related !== null) {
                    self::resolveSorts($paths, [...$relation->sorts(), ...\array_map(static fn(SortDirective $directive): SortInterface => $directive->sort, $relation instanceof DefaultSortedRelationInterface ? $relation->defaultSort() : [])], $related->allFields(), new RelationHop($relation, $type, $relation->column() ?? $relation->name()), $related::$type);
                }
            }
        } catch (\LogicException $e) {
            throw new \LogicException(\sprintf('The JSON:API resource for type "%s" on server "%s" declares a sort that cannot run: %s', $type, $serverName, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Refuses a {@see WhereHasMatching} over an inverse relation among `$fields`.
     *
     * @param iterable<FilterInterface> $filters
     * @param iterable<FieldInterface>  $fields
     *
     * @throws \LogicException
     */
    private static function guardMatchingAcrossInverse(iterable $filters, iterable $fields): void
    {
        foreach ($filters as $filter) {
            if ($filter instanceof WhereGroup) {
                self::guardMatchingAcrossInverse($filter->children, $fields);
            }
            if (!$filter instanceof WhereHasMatching) {
                continue;
            }
            foreach ($fields as $field) {
                if ($field instanceof BelongsToMany && $field->isInverse() && $field->name() === $filter->relationship) {
                    throw DoctrineFilterHandler::matchingAcrossInverse($filter, $field);
                }
            }
        }
    }

    /**
     * Resolves every sort reaching through relations, so a path naming no relation,
     * crossing a to-many or reaching no stored field fails the build. A sort family's
     * sorts resolve per request.
     *
     * @param list<SortInterface>      $sorts
     * @param iterable<FieldInterface> $fields
     */
    private static function resolveSorts(ThroughPathResolver $paths, array $sorts, iterable $fields, ?RelationHop $under = null, string $type = ''): void
    {
        foreach ($sorts as $sort) {
            $paths->resolveSort($sort, $fields, $under, $type);
        }
    }

    /**
     * Refuses a pivot relation's `pivot.`-prefixed relationship filter when its related
     * type declares a relation stored as `pivot`, since the path could then mean that
     * relation as much as the pivot row.
     *
     * @throws \LogicException
     */
    private static function guardPivotRowFilters(RelationInterface $relation, AbstractResource $related): void
    {
        if (!$relation instanceof BelongsToMany || $relation->storedPivotFields() === []) {
            return;
        }

        foreach ($related->allFields() as $field) {
            if (!$field instanceof RelationInterface || $field->column() !== 'pivot') {
                continue;
            }

            foreach ($relation->allFilters() as $filter) {
                if (RelationCriteriaFactory::startsFromPivotRow($filter)) {
                    throw new \LogicException(\sprintf(
                        'Filter "%s" of relation "%s" starts its path at "pivot.", which is ambiguous: the related type "%s" declares the relation "%s" stored as "pivot". Store that relation under another name with storedAs().',
                        $filter->key(),
                        $relation->name(),
                        $related::$type,
                        $field->name(),
                    ));
                }
            }
        }
    }

    /**
     * Runs core's action declaration check over the type's actions on `$serverName` with
     * the type's filter keys, so an action listing a filter the type does not declare
     * fails the build.
     */
    private function guardActionFilters(string $serverName, string $type): void
    {
        $actions = $this->actions?->forServerType($serverName, $type) ?? [];
        $listed = \array_filter($actions, static fn(ActionDescriptor $action): bool => \is_array($action->filters) && $action->filters !== []);
        if ($listed === []) {
            return;
        }

        $resource = $this->typeMetadata->resourceFor($this->servers->get($serverName), $type);
        $keys = \array_map(
            static fn(FilterInterface $filter): string => $filter->key(),
            $resource?->allFilters() ?? [],
        );

        foreach ($listed as $action) {
            try {
                ActionDeclarations::validate($type, [new ActionMetadata($action)], $keys);
            } catch (\LogicException $e) {
                throw new \LogicException(\sprintf(
                    'The #[AsJsonApiAction] on %s is invalid on server "%s": %s',
                    $action->handlerServiceId,
                    $serverName,
                    $e->getMessage(),
                ), 0, $e);
            }
        }
    }

    /**
     * Asserts that no relation on `$serverName` exposes its related endpoint to a type
     * the server does not register — the fault core's OpenAPI projector refuses to
     * build a document over.
     *
     * {@see ProjectedTypes::relatedOnly()} is the rule and the only thing consulted to
     * decide whether there is a fault. The walk below runs only once that has reported
     * something, purely to attribute the offending type back to the relation that
     * exposed it, so the thrown {@see RelatedTypeNotRegistered} can name the parent and
     * the member — and carry core's own wording for the three ways out.
     */
    private function guardRelatedEndpointTargets(string $serverName): void
    {
        $metadata = $this->metadata->forServer($serverName);
        $offending = ProjectedTypes::relatedOnly($metadata);
        if ($offending === []) {
            return;
        }

        foreach ($metadata->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (!$relation->exposesRelatedEndpoint()) {
                    continue;
                }

                foreach ($relation->relatedTypes() as $relatedType) {
                    if (\in_array($relatedType, $offending, true)) {
                        throw new RelatedTypeNotRegistered($serverName, $type->type(), $relation->name(), $relatedType);
                    }
                }
            }
        }
    }

    /**
     * Asserts that every candidate serializer of a polymorphic relation declared on
     * `$type` discriminates members by class — i.e. an `AbstractResource` candidate
     * overrides {@see AbstractResource::getType()}, the per-member discriminator
     * core's {@see RelationInterface::resolveSerializer()} compares against. A
     * candidate that does not override it returns `static::$type` unconditionally and
     * so silently claims (and mis-serializes) members of its siblings' types.
     *
     * Only polymorphic relations are checked: a monomorphic relation
     * (`relatedTypes()` of one) short-circuits in `resolveSerializer()` and never
     * compares `getType()`, so a non-overriding `getType()` is harmless there. Nor is a
     * relation that stores its targets' identifiers (an identified `MorphTo` or
     * `MorphToMany`), whose stored pair names each target's type. A
     * non-`AbstractResource` (custom) candidate owns its own `getType` and is skipped.
     */
    private function guardPolymorphicDiscrimination(string $serverName, string $type): void
    {
        $server = $this->servers->get($serverName);

        foreach ($this->typeMetadata->relationsFor($server, $type) as $relation) {
            $relatedTypes = $relation->relatedTypes();
            if (\count($relatedTypes) < 2) {
                continue; // a monomorphic relation never compares getType()
            }

            // An identified MorphTo or MorphToMany renders and gates each target as its
            // stored pair's type, so it never compares getType().
            if ($relation instanceof StoresIdentifiersInterface && $relation->storesIdentifiers()) {
                continue;
            }

            foreach ($relatedTypes as $candidateType) {
                if (!$server->hasSerializerFor($candidateType)) {
                    continue;
                }

                $candidate = $server->serializerFor($candidateType);
                if (!$candidate instanceof AbstractResource) {
                    continue; // a custom serializer owns its own getType
                }

                $declaringClass = (new \ReflectionMethod($candidate, 'getType'))->getDeclaringClass()->getName();
                if ($declaringClass === AbstractResource::class) {
                    throw new \LogicException(\sprintf(
                        'The polymorphic relationship "%s" on type "%s" lists candidate type "%s", whose '
                        . 'resource (%s) does not override getType(): it returns its static $type for every '
                        . 'object, so it would silently claim and mis-serialize members of the relationship\'s '
                        . 'other types. Override getType() on %s to discriminate the member by class (e.g. with '
                        . 'instanceof).',
                        $relation->name(),
                        $type,
                        $candidateType,
                        $candidate::class,
                        $candidate::class,
                    ));
                }
            }
        }
    }

    /**
     * Fails when a relation on `$type` declares a read or mutate security expression
     * (a string) and the app lacks something needed to evaluate it.
     */
    private function guardRelationSecurity(string $serverName, string $type): void
    {
        if ($this->unenforceableSecurity === []) {
            return;
        }

        $declarations = [];
        foreach ($this->typeMetadata->relationsFor($this->servers->get($serverName), $type) as $relation) {
            foreach (['read' => $relation->securityRead(), 'mutate' => $relation->securityMutate()] as $kind => $security) {
                if (\is_string($security)) {
                    $declarations[] = \sprintf('relationship "%s" on type "%s" (security %s)', $relation->name(), $type, $kind);
                }
            }
        }

        if ($declarations !== []) {
            throw UnenforceableSecurityException::for($declarations, \array_values($this->unenforceableSecurity));
        }
    }
}
