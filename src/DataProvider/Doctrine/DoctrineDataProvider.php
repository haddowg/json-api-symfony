<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\Query\QueryException;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\Keyset\CursorTokenMinter;
use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Collection\Keyset\KeysetResolver;
use haddowg\JsonApi\Collection\LinkRows\LinkRowKeysInterface;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQueryInterface;
use haddowg\JsonApi\Collection\WindowExecutor;
use haddowg\JsonApi\Exception\SortParamUnrecognized;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Resource\Filter\FilterDefaults;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Resource\Sort\SortMatcher;
use haddowg\JsonApi\Resource\Through\PivotRowRelations;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApiBundle\Action\ActionDescriptor;
use haddowg\JsonApiBundle\DataProvider\AdmitsIdsInterface;
use haddowg\JsonApiBundle\DataProvider\AdmitsRowsInterface;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\CriteriaApplier;
use haddowg\JsonApiBundle\DataProvider\DataProviderInterface;
use haddowg\JsonApiBundle\DataProvider\FetchesByIdsInterface;
use haddowg\JsonApiBundle\DataProvider\FilterPaths;
use haddowg\JsonApiBundle\DataProvider\ForeignKeyParents;
use haddowg\JsonApiBundle\DataProvider\KeysCursorSortsInterface;
use haddowg\JsonApiBundle\DataProvider\LoadsRowsInterface;
use haddowg\JsonApiBundle\DataProvider\PivotAwareProviderInterface;
use haddowg\JsonApiBundle\DataProvider\PivotCollectionResult;
use haddowg\JsonApiBundle\DataProvider\PivotCursorCollectionResult;
use haddowg\JsonApiBundle\DataProvider\PivotFields;
use haddowg\JsonApiBundle\DataProvider\ProjectsLinkageInterface;
use haddowg\JsonApiBundle\DataProvider\QueriesFilteredCollectionInterface;
use haddowg\JsonApiBundle\DataProvider\ReadsByForeignKeyInterface;
use haddowg\JsonApiBundle\DataProvider\ReadsLinkRowsInterface;
use haddowg\JsonApiBundle\DataProvider\RelatedBatch;
use haddowg\JsonApiBundle\DataProvider\ScopesRelatedReadsInterface;
use haddowg\JsonApiBundle\DataProvider\ScopesToParentsInterface;
use haddowg\JsonApiBundle\DataProvider\TranslatesStoredKeysInterface;
use haddowg\JsonApiBundle\Serializer\RequestScopedOutputTimezone;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;

/**
 * The reference Doctrine ORM read provider, wired only when `doctrine/orm` is
 * installed **and** at least one resource maps an entity (the
 * {@see \haddowg\JsonApiBundle\DependencyInjection\Compiler\DoctrineEntityMapPass}
 * removes the service otherwise), because Doctrine is a `require-dev` +
 * `suggest` dependency, not a hard one.
 *
 * A collection fetch is one `QueryBuilder` pipeline: every supporting
 * {@see DoctrineExtensionInterface} customizes the builder first (base
 * constraints, query shaping), then the shared {@see CriteriaApplier} matches
 * the requested `filter[…]`/`sort` parameters against the declared
 * vocabularies and pushes each down through the
 * {@see DoctrineFilterHandler}/{@see DoctrineSortHandler}; a windowed fetch
 * then runs a `COUNT` over the filtered (un-ordered, un-windowed) query before
 * applying the window as `LIMIT`/`OFFSET` — items are never over-fetched.
 * That pipeline selects only the page's ids and the values its order reads; the
 * rows then load by id in a second query with the extensions applied again
 * ({@see IdsFirstQuery}, {@see ExtensionPhase}). Every list read, related, pivot
 * and batched include reads included, runs the same way.
 * Single fetches run through the same extension pipeline (so a scope holds for
 * `GET /{type}/{id}` too), falling back to `find()` — and its identity-map
 * fast path — only when no extension supports the type.
 *
 * The `type → entity-class` map is populated by the
 * {@see \haddowg\JsonApiBundle\DependencyInjection\Compiler\DoctrineEntityMapPass}
 * from each resource's `#[AsJsonApiResource(entity: …)]` declaration.
 *
 * One instance serves every entity-mapped type — a different entity class per
 * type — so `TEntity` cannot narrow past `object`.
 *
 * When a type's resource attaches an id encoder ({@see \haddowg\JsonApi\Resource\Field\Id::encodeUsing()})
 * the JSON:API `id` is the wire form of a distinct storage key, so this provider
 * **decodes** the route `{id}` to its storage key (via the injected
 * {@see IdEncoderResolver}) before every lookup — the wire-id SPI never changes,
 * only the Doctrine impl decodes. An undecodable id short-circuits to a
 * `404` (no query runs). A type with no encoder decodes to itself, so the path is
 * identical to today.
 *
 * Includes are batch eager-loaded by the provider-agnostic
 * {@see \haddowg\JsonApiBundle\DataProvider\RelatedIncludeBatcher},
 * which drives this provider's {@see fetchRelatedCollectionBatch()} in plain-include
 * (fast-path) mode one query per level — the successor to the dissolved
 * `PreloadsIncludesInterface` + `shipmonk/doctrine-entity-preloader`. A relation this
 * provider cannot batch (a computed/`extractUsing` column that is not a real
 * association, or a composite-id target) returns an empty batch, so the orchestrator's
 * write-back is a no-op and the relation renders lazily — the document is identical.
 *
 * @implements DataProviderInterface<object>
 * @implements PivotAwareProviderInterface<object>
 */
final class DoctrineDataProvider implements DataProviderInterface, PivotAwareProviderInterface, ScopesRelatedReadsInterface, AdmitsRowsInterface, LoadsRowsInterface, FetchesByIdsInterface, AdmitsIdsInterface, QueriesFilteredCollectionInterface, LinkRowQueryInterface, LinkRowKeysInterface, ReadsLinkRowsInterface, ReadsByForeignKeyInterface, ScopesToParentsInterface, KeysCursorSortsInterface, PivotRowRelations, TranslatesStoredKeysInterface, ProjectsLinkageInterface
{
    /**
     * The root alias every generated QueryBuilder uses; handlers re-read it
     * from the builder, so this is a naming choice, not a contract.
     */
    private const string ROOT_ALIAS = 'resource';

    /**
     * The alias of the association rows a pivot query compares its row with to keep one
     * row per far member.
     */
    private const string PIVOT_REPRESENTATIVE_ALIAS = 'jsonapi_pivot_rep';

    /**
     * The scalar a pivot window selects a member's alternate key under.
     */
    private const string ALTERNATE_KEY_ALIAS = 'jsonapi_far_alternate';

    private readonly CriteriaApplier $applier;

    private readonly WindowExecutor $windowExecutor;

    private readonly DoctrineFilterHandler $filterHandler;

    private readonly DoctrineSortHandler $sortHandler;

    private readonly RelationScope $relationScope;

    private readonly KeysetResolver $keysetResolver;

    private readonly CursorTokenMinter $minter;

    /**
     * @var list<DoctrineExtensionInterface>
     */
    private readonly array $extensions;

    private readonly WindowedRelationBatch $windowedBatch;

    private readonly DoctrineIdentifiers $ids;

    private readonly DoctrineLinkRows $linkRows;

    private readonly DoctrineTargetEncoders $targetEncoders;

    private readonly DoctrinePivotRowRelations $pivotRows;

    private readonly IdsFirstQuery $idsFirst;

    private readonly DoctrineAlternateKeys $keys;

    /**
     * @param array<string, class-string>            $entityClassByType a `type → entity FQCN` map
     * @param IdEncoderResolver                      $idEncoders        resolves a type's id encoder (route `{id}` decode)
     * @param iterable<DoctrineExtensionInterface>   $extensions        in descending tag-priority order
     * @param ?PivotAssociationResolver              $pivotAssociations resolves a `belongsToMany` pivot relation's association entity (always wired under Doctrine)
     * @param bool                                   $windowFunctions   whether the windowed-include batch runs the bounded ROW_NUMBER/COUNT OVER native query (`json_api.doctrine.window_functions`, default true) or the per-parent bounded fallback
     * @param iterable<DoctrineFilterArmInterface>   $filterArms        author arms for custom `FilterInterface` types (autoconfigured tag)
     * @param iterable<DoctrineSortArmInterface>     $sortArms          author arms for custom `SortInterface` types (autoconfigured tag)
     * @param ?RequestScopedOutputTimezone           $outputTimezone    the current server's output zone, applied to the pivot DateTime values the provider renders
     * @param ?AppliedExtensions                     $appliedExtensions records the extensions applied in the request, to explain an alias Doctrine finds defined twice
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly array $entityClassByType,
        private readonly IdEncoderResolver $idEncoders,
        iterable $extensions = [],
        private readonly ?PivotAssociationResolver $pivotAssociations = null,
        private readonly bool $windowFunctions = true,
        iterable $filterArms = [],
        iterable $sortArms = [],
        private readonly ?RequestScopedOutputTimezone $outputTimezone = null,
        private readonly ?AppliedExtensions $appliedExtensions = null,
    ) {
        $this->extensions = \is_array($extensions) ? \array_values($extensions) : \iterator_to_array($extensions, false);
        $this->targetEncoders = new DoctrineTargetEncoders($this->entityManager, $this->entityClassByType, $this->idEncoders);
        $this->pivotRows = new DoctrinePivotRowRelations($this->entityManager, $this->entityClassByType, $this->pivotAssociations);
        $this->ids = new DoctrineIdentifiers($this->entityManager);
        $this->keys = new DoctrineAlternateKeys($this->entityManager, $this->idEncoders, $this->ids, $this->entityClassByType);
        $this->applier = new CriteriaApplier();
        $this->windowExecutor = new WindowExecutor();
        $this->filterHandler = new DoctrineFilterHandler(
            $filterArms,
            fn(BelongsToMany $relation, string $ownerClass): ?PivotAssociation => $this->pivotAssociations !== null && isset($this->entityClassByType[$relation->relatedTypes()[0] ?? ''])
                ? $this->pivotAssociations->discover($relation, $ownerClass, $this->entityClassByType[$relation->relatedTypes()[0]])
                : null,
            fn(string $class, array $named): ?IdEncoderInterface => $this->targetEncoders->encoderFor($class, $named),
            $this->appliedExtensionsFor(...),
            fn(string $type): ?string => $this->entityClassByType[$type] ?? null,
            // A WhereMorph selection arrives decoded, so a type's encoder renders it as the wire id.
            fn(RelationInterface $relation, string $type, array $keys): ?array => $this->storesPrimaryKeys($relation, $type)
                ? \array_values($this->storedKeysOfWireIds($type, \array_map(fn(string $key): string => $this->idEncoders->encoderFor($type)?->encode($key) ?? $key, $keys)))
                : null,
            $this->admitStoredKeys(...),
            $this,
            fn(string $type): array => [$this->keys->field($type), $this->idEncoders->encoderFor($type)],
        );
        $this->sortHandler = new DoctrineSortHandler($sortArms, $this->appliedExtensionsFor(...));
        $this->linkRows = new DoctrineLinkRows($this->entityManager, $this->filterHandler, $this->sortHandler);
        $this->relationScope = new RelationScope($this->entityManager, $this->ids);
        $this->idsFirst = new IdsFirstQuery($this->entityManager, $this->ids);
        $this->keysetResolver = new KeysetResolver();
        $this->minter = new CursorTokenMinter(new CursorCodec());
        $this->windowedBatch = new WindowedRelationBatch(
            $this->entityManager,
            $this->idEncoders,
            $this->applier,
            $this->filterHandler,
            $this->sortHandler,
            $this->keysetResolver,
            $this->minter,
            $this->ids,
            $this->idsFirst,
            $this->keys,
        );
    }

    public function supports(string $type): bool
    {
        return isset($this->entityClassByType[$type]);
    }


    public function fetchOne(string $type, string $id): ?object
    {
        $entityClass = $this->entityClassFor($type);

        // An alternate key is compared in a query: find() only reads the primary key.
        $alternate = $this->keys->field($type);
        if ($alternate !== null) {
            $metadata = $this->entityManager->getClassMetadata($entityClass);
            $builder = $this->entityManager->getRepository($entityClass)->createQueryBuilder(self::ROOT_ALIAS);
            if (!$this->keys->whereWireIdsAre($builder, $type, $metadata, $alternate, self::ROOT_ALIAS, [$id], 'jsonapi_id')) {
                return null;
            }
            $builder->setMaxResults(1);
            $builder = $this->extend($builder, new ExtensionContext($type, QueryPurpose::FetchOne, aliases: ExtensionAliases::of($builder)));
            $result = $builder->getQuery()->getOneOrNullResult();

            return \is_object($result) ? $result : null;
        }

        // Decode the wire id to its storage key when the type declares an encoder.
        // An undecodable id is a 404: no entity holds that key, so short-circuit
        // without querying (the SPI stays wire-id — only this impl decodes).
        $encoder = $this->idEncoders->encoderFor($type);
        if ($encoder !== null) {
            $storageKey = $encoder->decode($id);
            if ($storageKey === null) {
                return null;
            }
        } else {
            $storageKey = $id;
        }

        // The key in the form the entity holds it (a `uuid` id's Uuid object), in each
        // case a text column may keep a uuid-like key in; a key its id type cannot
        // convert matches no row.
        $metadata = $this->entityManager->getClassMetadata($entityClass);
        $storageKeys = $this->storageKeyForms($metadata, $storageKey);
        if ($storageKeys === []) {
            return null;
        }

        $extensions = $this->extensionsFor($type);
        if ($extensions === []) {
            foreach ($storageKeys as $key) {
                $entity = $this->entityManager->find($entityClass, $key);
                if ($entity !== null) {
                    return $entity;
                }
            }

            return null;
        }

        $builder = $this->entityManager
            ->getRepository($entityClass)
            ->createQueryBuilder(self::ROOT_ALIAS);

        // String-id lookups imply a single-field identifier (composite ids
        // cannot round-trip through one JSON:API id segment anyway).
        $builder->andWhere(DoctrineIdentifiers::path($metadata, self::ROOT_ALIAS) . ' IN (:jsonapi_id)');
        $this->ids->bindList($builder, 'jsonapi_id', $metadata, $storageKeys);
        $builder->setMaxResults(1);

        // The SPI fetchOne carries no request, so the context's request is null.
        $builder = $this->extend($builder, new ExtensionContext($type, QueryPurpose::FetchOne, aliases: ExtensionAliases::of($builder)));

        $result = $builder->getQuery()->getOneOrNullResult();

        return \is_object($result) ? $result : null;
    }

    /**
     * `$storageKey` in the form the entity holds it, once for each case a text column may
     * keep a uuid-like key in ({@see StoredIdForms::forms()}), leaving out a form the id
     * type can't convert and a repeat of one it converts to the same key.
     *
     * @param \Doctrine\ORM\Mapping\ClassMetadata<object> $metadata
     *
     * @return list<mixed>
     */
    private function storageKeyForms(\Doctrine\ORM\Mapping\ClassMetadata $metadata, mixed $storageKey): array
    {
        $forms = [];
        foreach (StoredIdForms::forms(null, [$storageKey]) as $form) {
            $php = $this->ids->toPhp($metadata, $form);
            $key = $php === null ? null : $this->ids->key($metadata, $php);
            if ($key !== null) {
                $forms[$key] ??= $php;
            }
        }

        return \array_values($forms);
    }

    /**
     * One `WHERE id IN (...)` load with the type's extensions applied under
     * {@see QueryPurpose::FetchRelatedCollection}. The ids come off the parents
     * unscoped, so this load is the scope, as the to-one include's id load is.
     */
    public function fetchByIds(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        $entityClass = $this->entityClassFor($type);
        $metadata = $this->entityManager->getClassMetadata($entityClass);
        if ($metadata->isIdentifierComposite) {
            return [];
        }

        $alternate = $this->keys->field($type);
        if ($alternate !== null) {
            if ($ids === []) {
                return [];
            }

            $builder = $this->entityManager->getRepository($entityClass)->createQueryBuilder(self::ROOT_ALIAS);
            if (!$this->keys->whereWireIdsAre($builder, $type, $metadata, $alternate, self::ROOT_ALIAS, $ids, 'jsonapi_target_ids')) {
                return [];
            }
            $builder = $this->extend($builder, new ExtensionContext($type, QueryPurpose::FetchRelatedCollection, $request, aliases: ExtensionAliases::of($builder)));
            $loaded = $builder->getQuery()->getResult();
            \assert(\is_array($loaded));

            return \array_values(\array_filter($loaded, \is_object(...)));
        }

        $encoder = $this->idEncoders->encoderFor($type);
        $keys = [];
        foreach ($ids as $id) {
            $storageKey = $encoder !== null ? $encoder->decode($id) : $id;
            $key = $storageKey !== null ? $this->ids->toPhp($metadata, $storageKey) : null;
            if ($key !== null) {
                $keys[] = $key;
            }
        }

        return \array_values($this->loadToOneTargets($entityClass, $metadata, $type, $keys, $request));
    }

    /**
     * Projects a single-valued association to a type whose `Id` reads an alternate key:
     * the target's primary key comes off the parent's reference without loading it, and
     * one `SELECT pk, alternate key` under the related type's extensions gives the page's
     * wire ids. Any other relation, or a type whose `Id` reads the primary key, isn't
     * projected: a reference renders the primary key without a load already.
     */
    public function projectToOneLinkage(string $parentType, array $parents, RelationInterface $relation, string $relatedType, JsonApiRequestInterface $request): ?array
    {
        if ($parents === [] || !isset($this->entityClassByType[$relatedType]) || $this->keys->field($relatedType) === null) {
            return null;
        }

        $property = $relation->column() ?? $relation->name();
        foreach ($parents as $parent) {
            if (!$this->isEntity($parent)) {
                return null;
            }
            $metadata = $this->entityManager->getClassMetadata($parent::class);
            if (!$metadata->hasAssociation($property) || !$metadata->isSingleValuedAssociation($property)) {
                return null;
            }
        }

        $relatedMetadata = $this->entityManager->getClassMetadata($this->entityClassFor($relatedType));
        $targets = [];
        foreach ($parents as $parent) {
            $this->entityManager->initializeObject($parent);
            $targets[\spl_object_id($parent)] = $this->toOneTargetId($parent, $property, $relatedMetadata);
        }

        $scope = $this->extensionsFor($relatedType) !== [] ? $this->scopeOf($relatedType, $request) : null;
        $wireIds = $this->keys->wireIdsOfKeys($relatedType, $relatedMetadata, \array_values(\array_filter($targets, static fn(?string $key): bool => $key !== null)), $scope);

        return \array_map(static fn(?string $key): ?string => $key === null ? null : $wireIds[$key] ?? null, $targets);
    }

    /**
     * Whether `$relation`'s pairs of `$type` hold a primary key that isn't the wire id: the
     * type's Id reads an alternate key and the relation doesn't store alternate keys.
     */
    private function storesPrimaryKeys(RelationInterface $relation, string $type): bool
    {
        if (($relation instanceof MorphTo || $relation instanceof MorphToMany) && $relation->storesAlternateKeys()) {
            return false;
        }

        return $this->translatesStoredKeys($type);
    }

    /**
     * The values among `$stored`, ids a morph relation stores for `$type`, whose rows the
     * type's scope admits, when the type's Id reads an alternate key; `null` otherwise.
     *
     * @param \Closure(): list<mixed> $stored
     *
     * @return list<mixed>|null
     */
    private function admitStoredKeys(RelationInterface $relation, string $type, \Closure $stored, ?JsonApiRequestInterface $request): ?array
    {
        if (!$this->translatesStoredKeys($type)) {
            return null;
        }

        $stored = $stored();

        $metadata = $this->entityManager->getClassMetadata($this->entityClassFor($type));
        $alternate = $this->keys->field($type);
        if (!$this->storesPrimaryKeys($relation, $type) && $alternate !== null) {
            return $this->keys->admittedAlternateValues($type, $metadata, $alternate, $stored, $this->scopeOf($type, $request));
        }

        $admitted = $this->keys->wireIdsOfKeys($type, $metadata, $stored, $this->scopeOf($type, $request));

        return \array_values(\array_filter($stored, fn(mixed $key): bool => isset($admitted[$this->ids->key($metadata, $key) ?? ''])));
    }

    public function translatesStoredKeys(string $type): bool
    {
        return isset($this->entityClassByType[$type]) && $this->keys->field($type) !== null;
    }

    public function wireIdsOfStoredKeys(string $type, array $keys): array
    {
        $metadata = $this->entityManager->getClassMetadata($this->entityClassFor($type));
        $byKey = $this->keys->wireIdsOfKeys($type, $metadata, $keys);

        $wireIds = [];
        foreach ($keys as $key) {
            $mapKey = $this->ids->key($metadata, $key);
            if ($mapKey !== null && isset($byKey[$mapKey])) {
                $wireIds[(string) $key] = $byKey[$mapKey];
            }
        }

        return $wireIds;
    }

    public function storedKeysOfWireIds(string $type, array $wireIds): array
    {
        $metadata = $this->entityManager->getClassMetadata($this->entityClassFor($type));
        $keys = [];
        foreach ($this->keys->keysOfWireIds($type, $metadata, $wireIds) as $wireId => $key) {
            $database = $this->ids->toDatabase($metadata, $key);
            if (\is_int($database) || \is_string($database)) {
                $keys[(string) $wireId] = $database;
            }
        }

        return $keys;
    }

    /**
     * A closure applying `$type`'s query extensions to a builder, as a related read is
     * scoped.
     *
     * @return \Closure(QueryBuilder): QueryBuilder
     */
    private function scopeOf(string $type, ?JsonApiRequestInterface $request): \Closure
    {
        return fn(QueryBuilder $builder): QueryBuilder => $this->extend($builder, new ExtensionContext($type, QueryPurpose::FetchRelatedCollection, $request, aliases: ExtensionAliases::of($builder)));
    }

    /**
     * A type is scoped when a query extension applies to it.
     */
    public function scopesFetchByIds(string $type): bool
    {
        return $this->extensionsFor($type) !== [];
    }

    /**
     * One id-only query under the type's extensions, reported as FetchRelatedCollection
     * like {@see fetchByIds()}.
     */
    public function admitIds(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        $entityClass = $this->entityClassFor($type);
        $metadata = $this->entityManager->getClassMetadata($entityClass);
        if ($metadata->isIdentifierComposite || $ids === []) {
            return [];
        }

        if ($this->keys->field($type) !== null) {
            // A numeric wire id comes back from the keys as an integer.
            return \array_map(\strval(...), \array_keys($this->keys->keysOfWireIds($type, $metadata, $ids, $this->scopeOf($type, $request))));
        }

        $encoder = $this->idEncoders->encoderFor($type);
        $keys = [];
        $wireIdsByKey = [];
        foreach ($ids as $id) {
            $storageKey = $encoder !== null ? $encoder->decode($id) : $id;
            $value = $storageKey !== null ? $this->ids->toPhp($metadata, $storageKey) : null;
            $key = $value !== null ? $this->ids->key($metadata, $value) : null;
            if ($key !== null) {
                $keys[$key] = $value;
                $wireIdsByKey[$key][] = $id;
            }
        }

        $criteria = new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []));
        $admitted = $this->matchingToOneTargetIds($entityClass, $type, $criteria, \array_values($keys), $request);

        $wireIds = [];
        foreach ($wireIdsByKey as $key => $forKey) {
            if (isset($admitted[$key])) {
                \array_push($wireIds, ...$forKey);
            }
        }

        return $wireIds;
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        $entityClass = $this->entityClassFor($type);

        // The primary collection: the SPI fetchCollection carries no request, so the
        // context's request is null. A related load of the same type reports the
        // distinct FetchRelatedCollection purpose (and carries the request).
        [$builder, $load] = $this->listRead($type, QueryPurpose::FetchCollection);

        // A cursor (keyset) window is its own pushed-down execution (the keyset
        // WHERE + the forced NULL=largest ORDER BY); the OffsetWindow / null-window
        // path stays byte-identical below. The keyset still applies the FILTERS via
        // the shared applier (and validates `?sort` through the resolver) but builds
        // its OWN order, never the plain sort handler.
        if ($criteria->window instanceof CursorWindow) {
            return $this->runCursor($entityClass, $builder, $criteria, $criteria->window, $load);
        }

        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler);

        // Count-free by default: the executor counts the pre-window total and
        // fetches the windowed page only when the handler resolved a COUNT for this
        // fetch (the paginator's withCount() author opt-in, or ?withCount=_self_ under
        // a countable() resource); otherwise it fetches count-free via the window+1
        // probe (no COUNT) and reports `hasMore`. Each page is an ids query, then a load
        // of those ids.
        return $this->windowed($builder, $criteria, $load);
    }

    /**
     * Runs `$builder`, already filtered and sorted, through `$criteria`'s window, each read
     * an ids query and a load through `$load` ({@see IdsFirstQuery::window()}).
     *
     * @param \Closure(): QueryBuilder $load
     *
     * @return CollectionResult<object>
     */
    private function windowed(QueryBuilder $builder, CollectionCriteria $criteria, \Closure $load): CollectionResult
    {
        return $this->idsFirst->window(
            $builder,
            $load,
            $criteria->window,
            $criteria->wantsCount,
            count: fn(): int => $this->count($builder),
            map: static fn(array $rows): array => IdsFirstQuery::firstOccurrences(\array_column($rows, 0)),
        );
    }

    /**
     * The two queries of a list read of `$type`: the ids query, `$builder` or a fresh
     * builder rooted on the entity, with the type's extensions applied for `$purpose` in
     * the {@see ExtensionPhase::Ids} phase, and the loader that builds its load query, a
     * fresh builder with the extensions applied again for `$purpose` in the
     * {@see ExtensionPhase::Load} phase. The ids are added by {@see IdsFirstQuery}.
     *
     * @return array{QueryBuilder, \Closure(): QueryBuilder}
     */
    private function listRead(string $type, QueryPurpose $purpose, ?JsonApiRequestInterface $request = null, ?ActionDescriptor $action = null, ?QueryBuilder $builder = null): array
    {
        $entityClass = $this->entityClassFor($type);
        $builder ??= $this->entityManager->getRepository($entityClass)->createQueryBuilder(self::ROOT_ALIAS);

        return [
            $this->extend($builder, new ExtensionContext($type, $purpose, $request, $action, ExtensionAliases::of($builder), ExtensionPhase::Ids)),
            function () use ($type, $entityClass, $purpose, $request, $action): QueryBuilder {
                $builder = $this->entityManager->getRepository($entityClass)->createQueryBuilder(self::ROOT_ALIAS);

                return $this->extend($builder, new ExtensionContext($type, $purpose, $request, $action, ExtensionAliases::of($builder), ExtensionPhase::Load));
            },
        ];
    }

    /**
     * The type's extensions under {@see QueryPurpose::ActionCollection}, then the action's
     * filters, on a fresh builder rooted on the entity.
     */
    public function queryFiltered(string $type, CollectionCriteria $criteria, ActionDescriptor $action): QueryBuilder
    {
        $builder = $this->entityManager
            ->getRepository($this->entityClassFor($type))
            ->createQueryBuilder(self::ROOT_ALIAS);

        $builder = $this->extend($builder, new ExtensionContext($type, QueryPurpose::ActionCollection, $criteria->request, $action, ExtensionAliases::of($builder), ExtensionPhase::Combined));

        return $this->applier->applyFilters($criteria, $builder, $this->filterHandler);
    }

    /**
     * Keyset batches on the single id field: each batch reads the ids after the last id
     * of the one before, then loads their rows, so a handler that changes or removes rows
     * never shifts a later batch. Before each batch after the first, the EntityManager
     * lets go of everything the iteration loaded or persisted, and keeps managed what it
     * managed before the first ({@see UnitOfWorkSnapshot::letGo()}).
     */
    public function eachFiltered(string $type, CollectionCriteria $criteria, ActionDescriptor $action, int $batch): iterable
    {
        $metadata = $this->entityManager->getClassMetadata($this->entityClassFor($type));
        $column = DoctrineIdentifiers::path($metadata, self::ROOT_ALIAS);

        [$base, $load] = $this->listRead($type, QueryPurpose::ActionCollection, $criteria->request, $action);
        $base = $this->applier->applyFilters($criteria, $base, $this->filterHandler);
        $base->resetDQLPart('orderBy');
        $base->orderBy($column, 'ASC');
        $base->setMaxResults($batch);
        $ids = $this->idsFirst->idsQuery($base);
        $idAliases = $this->idsFirst->idAliases($metadata);

        $managed = UnitOfWorkSnapshot::beforeBatches($this->entityManager);
        $after = null;
        do {
            $builder = clone $ids;
            if ($after !== null) {
                $builder->andWhere($column . ' > :jsonapi_each_after');
                $this->ids->bind($builder, 'jsonapi_each_after', $metadata, $after);
            }

            /** @var list<array<int|string, mixed>> $idRows */
            $idRows = $builder->getQuery()->getResult();
            foreach (IdsFirstQuery::firstOccurrences(\array_column($this->idsFirst->attach($idRows, $metadata, $idAliases, $load), 0)) as $entity) {
                yield $entity;
            }

            // The next batch starts after the last id the ids query read, whether or not
            // its row was still there to load.
            $more = \count($idRows) === $batch;
            if ($more) {
                $after = $idRows[\count($idRows) - 1][\reset($idAliases)] ?? null;
                $managed->letGo();
            }
        } while ($more);
    }

    /**
     * The cursor (keyset) execution pushed down to DQL — the twin of the in-memory
     * witness ({@see \haddowg\JsonApi\Collection\Keyset\InMemoryKeyset}),
     * which is the ground truth. It resolves the keyset columns
     * (the active sort + the appended/deduped PK; validates `?sort`), applies the
     * filters, checks the cursor against the resolved columns (a stale cursor →
     * 400), then via {@see DoctrineKeyset} builds the forced NULL=largest
     * `ORDER BY` and the IS-NULL-branched keyset `WHERE`, over-fetching `limit + 1`
     * through the shared {@see WindowExecutor::runCursor()}. A backward
     * (`page[before]`) page flips every direction (which flips the null bucket via
     * the leading `CASE WHEN c IS NULL` term) and the after-predicate, then reverses
     * the sliced rows to natural forward order before minting.
     *
     * The page is an ids query, which selects each keyset value it reads from the query
     * beside the id, then a load of those ids through `$load`.
     *
     * @param class-string             $entityClass
     * @param \Closure(): QueryBuilder $load
     *
     * @return CursorCollectionResult<object>
     */
    private function runCursor(
        string $entityClass,
        QueryBuilder $builder,
        CollectionCriteria $criteria,
        CursorWindow $window,
        \Closure $load,
    ): CursorCollectionResult {
        $metadata = $this->entityManager->getClassMetadata($entityClass);
        $pkColumn = $metadata->getSingleIdentifierFieldName();

        $columns = $this->resolveKeysetColumns($criteria, $pkColumn, $paths);

        // Apply the FILTERS only (the keyset owns the order). A sort-stripped,
        // window-less criteria reuses the shared applier so the filter semantics
        // are identical to a plain fetch, and the empty sort adds no ORDER BY.
        $builder = $this->applier->apply(
            $this->filtersOnly($criteria),
            $builder,
            $this->filterHandler,
            $this->sortHandler,
        );

        // page[before] wins over page[after]: a backward page flips the directions
        // (incl. the null bucket) and the after-predicate, so "after under the
        // reversed order" is "before under the natural order".
        $backward = $window->before !== null;
        $boundary = $backward ? $window->before : $window->after;
        $orderColumns = $backward
            ? \array_map(static fn(KeysetColumn $c): KeysetColumn => $c->flipped(), $columns)
            : $columns;

        if ($boundary !== null) {
            $parameter = $backward ? 'page[before]' : 'page[after]';
            $this->keysetResolver->assertFresh($boundary, $columns, $parameter);
        }

        // `?withCount=_self_` counts the filtered collection, before the keyset bound.
        $counter = $criteria->wantsCount ? clone $builder : null;

        $keyset = new DoctrineKeyset($metadata, self::ROOT_ALIAS, sorts: $this->sortHandler, ids: $this->ids);
        $order = static function () use ($keyset, $builder, $boundary, $orderColumns): void {
            if ($boundary !== null) {
                $keyset->applyAfter($builder, $boundary, $orderColumns);
            }
            $keyset->orderBy($builder, $orderColumns);
            $keyset->selectCursorValues($builder, $orderColumns);
        };
        // A level reaching through relations scopes its joins for the request.
        $paths !== null ? $this->sortHandler->withPaths($paths, $order) : $order();

        // Over-fetch limit+1 in the (possibly flipped) order. The ids query decides
        // `hasMore` and the slice, and selects every keyset value, so the cursors mint from
        // the values the rows were ordered by even when a row is updated or deleted before
        // its load. A backward page is reversed only after the slice.
        $total = $counter === null ? null : $this->count($counter);
        [$rows, $hasMore] = $this->idsFirst->probe((clone $builder)->setMaxResults($window->limit + 1), $load, $window->limit);
        $page = \array_values($backward ? \array_reverse($rows) : $rows);

        $minted = $keyset->mint($this->minter, $window, $columns, $page, $hasMore, total: $total);

        return new CursorCollectionResult(IdsFirstQuery::firstOccurrences(\array_column($page, 0)), $minted->cursorBefore, $minted->cursorAfter, $minted->hasPrevious, $minted->hasMore, $total);
    }

    public function keysCursorSort(string $type, SortInterface $sort): bool
    {
        return $this->sortHandler->keysCursorSort($sort);
    }

    /**
     * The keyset columns a cursor page of `$criteria` walks, each sort reaching through
     * relations resolved and checked as an offset page's is, and in `$paths` the paths its
     * joins read them with.
     *
     * @return list<KeysetColumn>
     */
    private function resolveKeysetColumns(CollectionCriteria $criteria, string $pkColumn, ?FilterPaths &$paths = null): array
    {
        [$columns, $paths] = $this->applier->keysetColumns($criteria, $this->keysetResolver->resolve(
            $criteria->queryParameters->sort,
            $criteria->sorts,
            $criteria->defaultSort,
            $pkColumn,
            request: $criteria->request,
        ));

        return $columns;
    }

    /**
     * A sort-stripped, window-less copy of `$criteria` so the shared applier
     * applies only its FILTERS on the cursor path (the keyset owns the order).
     */
    private function filtersOnly(CollectionCriteria $criteria): CollectionCriteria
    {
        return new CollectionCriteria(
            new QueryParameters(
                $criteria->queryParameters->fields,
                $criteria->queryParameters->includes,
                sort: [],
                filter: $criteria->queryParameters->filter,
                pagination: $criteria->queryParameters->pagination,
            ),
            $criteria->filters,
            sorts: [],
            window: null,
            defaultSort: [],
            aliasOf: $criteria->aliasOf,
            request: $criteria->request,
            paths: $criteria->paths,
        );
    }

    /**
     * Scopes a related to-many to its parent. A single-valued inverse
     * association (the OneToMany case, whose related entity carries the owning
     * foreign key) is scoped by that FK as a fast-path; any other to-many
     * (owning-side, or many-to-many on either side) is scoped by an `IN`
     * subquery rooted on the parent — the related entity stays the OUTER query
     * root, so the shared filter/sort/count/window machinery applies
     * identically to both branches. `$request` is unused (Doctrine push-down).
     *
     * A polymorphic to-many ({@see \haddowg\JsonApi\Resource\Field\MorphToMany},
     * `relatedTypes()` of more than one type) is a deliberate boundary — like the
     * many-to-many subquery scope above, this provider executes one scoped query
     * against a single related entity class, and a polymorphic collection's members
     * span entity classes, so there is no single query to run. It throws; a host
     * that needs it supplies a custom {@see DataProviderInterface} that resolves the
     * related members across types.
     */
    public function fetchRelatedCollection(
        string $relatedType,
        object $parent,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): CollectionResult {
        if (\count($relation->relatedTypes()) > 1) {
            throw $this->polymorphicToManyRefused($relation, 'a related collection', 'one scoped query');
        }

        $relatedClass = $this->entityClassFor($relatedType);

        // A foreign key decides the read; a parent another provider serves has no mapping
        // to scope by without one.
        if (ForeignKey::nameOf($relation) !== null) {
            return $this->fetchRelatedByForeignKey($relatedType, $parent, $relation, $criteria, $request);
        }
        if (!$this->isEntity($parent)) {
            throw $this->unmappedParent($parent, $relation);
        }

        // With no requested or default order the members come in the order a lazy load of
        // the collection gives them, as they do in the parent's linkage.
        $parentMetadata = $this->entityManager->getClassMetadata($parent::class);
        $property = $relation->column() ?? $relation->name();
        if ($parentMetadata->hasAssociation($property)) {
            $criteria = $this->withMappedOrder($criteria, $parentMetadata, $property);
        }

        $builder = $this->entityManager
            ->getRepository($relatedClass)
            ->createQueryBuilder(self::ROOT_ALIAS);

        // Scope the related-rooted query to the parent — a single-valued inverse
        // FK fast-path, otherwise an IN subquery rooted on the parent (the related
        // entity stays the outer root, so the shared machinery below is identical).
        $this->relationScope->scopeToParent($builder, self::ROOT_ALIAS, $relatedClass, $parent, $relation);

        [$builder, $load] = $this->listRead($relatedType, QueryPurpose::FetchRelatedCollection, $request, builder: $builder);

        return $this->relatedPage($relatedClass, $builder, $criteria, $load);
    }

    /**
     * Runs a related query already scoped to its parent through the related endpoint's
     * tail: a cursor window as a keyset page, else the criteria and the window, counted
     * only when the criteria asks.
     *
     * @param class-string             $relatedClass
     * @param \Closure(): QueryBuilder $load builds the query that loads the page's rows by id
     *
     * @return CollectionResult<object>
     */
    private function relatedPage(string $relatedClass, QueryBuilder $builder, CollectionCriteria $criteria, \Closure $load): CollectionResult
    {
        // A cursor (keyset) window on the related endpoint runs the SAME keyset
        // push-down as the primary collection: the builder is already scoped to
        // the parent above, so the parent-membership predicate simply rides the
        // WHERE alongside the filters while the keyset owns the order. The OffsetWindow /
        // null-window tail below stays byte-identical.
        if ($criteria->window instanceof CursorWindow) {
            return $this->runCursor($relatedClass, $builder, $criteria, $criteria->window, $load);
        }

        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler);

        // The window/count/count-free tail runs through the shared executor. Count-free by
        // default: the related endpoint counts only
        // when the handler resolved a COUNT for this fetch (`$criteria->wantsCount` —
        // the relation paginator's withCount() author opt-in, or ?withCount=_self_
        // under a countable() relation; the handler 400s an un-countable `_self_`
        // first). Otherwise the count-free branch runs (no COUNT; the probe
        // over-fetches by one and the surplus drives the count-free page's `next`
        // link).
        return $this->windowed($builder, $criteria, $load);
    }

    /**
     * The batched related-collection fetch for a page of parents (Approach B): ONE query scopes
     * the related entity to the WHOLE page and projects
     * the parent discriminator, the shared {@see CriteriaApplier} applies the
     * filters/sorts IN that query, the flat result is materialized, partitioned by
     * parent in PHP, and each partition windowed through the shared
     * {@see WindowExecutor} — so a windowed collection include costs O(N) statements
     * (one per relation), not O(M*N) (the per-parent
     * {@see fetchRelatedCollection()} loop the {@see \haddowg\JsonApiBundle\DataProvider\RelationshipWindowBatcher}
     * drove). Because the whole filtered set is materialized, the per-partition window
     * (the countable count / the count-free `hasMore` probe) is computed in PHP with no
     * further query.
     *
     * The scope has two shapes ({@see RelationScope::scopeBatchToParents()}): an
     * inverse-FK fast-path roots on the related entity and scopes by the owning FK
     * `IN` the page; an owning-side / many-to-many shape roots on the PARENT and joins
     * the related collection (mirroring {@see countRelated()}). Either way the related
     * entity is reachable under the scope's related alias, so the applier applies the
     * related vocabulary on it (passed as the default alias), and the parent
     * discriminator is selected so the rows partition by parent.
     *
     * A polymorphic to-many keeps the same boundary as {@see fetchRelatedCollection()}:
     * its members span entity classes, so there is no single scoped query — it throws
     * (supply a custom provider).
     *
     * @param list<object> $parents
     */
    public function fetchRelatedCollectionBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        if (\count($relation->relatedTypes()) > 1) {
            throw $this->polymorphicToManyRefused($relation, 'a related collection', 'one scoped query');
        }

        if ($parents === []) {
            return new RelatedBatch([]);
        }

        // A foreign key decides the read, whatever serves the parents.
        $foreignKey = $this->foreignKeyOf($relation);
        if ($foreignKey !== null) {
            $keyed = $this->foreignKeyParents($parentType, $parents);
            if ($keyed !== null) {
                return $this->fetchByForeignKey($relation->relatedTypes()[0] ?? $parentType, $relation, $foreignKey, $keyed, $criteria, $request);
            }
        }

        // An inverse relation reads another type's link rows by the parents' stored type and
        // key, so its parents need not be entities.
        $ownerType = $relation->relatedTypes()[0] ?? $parentType;
        if ($relation instanceof BelongsToMany && $relation->isInverse() && $this->supportsPivot($ownerType, $relation)) {
            return $this->fetchPivotBatch($parentType, $parents, $ownerType, $relation, $criteria, $request);
        }

        // Parents another provider serves need not be entities at all.
        try {
            $this->entityManager->getClassMetadata($parents[0]::class);
        } catch (\Doctrine\ORM\Mapping\MappingException|\Doctrine\Persistence\Mapping\MappingException) {
            return RelatedBatch::unsupported();
        }

        // The opt-out moves into how the provider batches: a column
        // that is not a real Doctrine association (a computed/extractUsing value, or an
        // alias that is not the association name), or a target with a composite id, is
        // not batchable here. A non-association is the model's own computed value, rendered
        // as it is; an association this cannot batch is unsupported, which the
        // orchestrator refuses when the related type is scoped.
        // A pivot belongsToMany reaches its members through the association entity, not a
        // parent property, so it reads through its own pivot query.
        $pivotRelatedType = $relation->relatedTypes()[0] ?? $parentType;
        if ($relation->isToMany() && $this->supportsPivot($pivotRelatedType, $relation)) {
            return $this->fetchPivotBatch($parentType, $parents, $pivotRelatedType, $relation, $criteria, $request);
        }

        $metadata = $this->entityManager->getClassMetadata($parents[0]::class);
        $property = $relation->column() ?? $relation->name();
        if (!$metadata->hasAssociation($property)) {
            return RelatedBatch::computed();
        }

        if (!$this->isBatchableAssociation($parents[0], $relation)) {
            return RelatedBatch::unsupported();
        }

        $relatedType = $relation->relatedTypes()[0] ?? $parentType;
        $relatedClass = $this->entityClassFor($relatedType);

        // A to-one include is the WHERE id IN (:targetIds) arm: the
        // page's target ids are projected as scalars off the already-loaded parents (no
        // proxy init), loaded in ONE id-IN query, and partitioned 1:1 to their parents.
        if (!$relation->isToMany()) {
            return $this->fetchToOneBatch($parentType, $parents, $relation, $relatedClass, $request);
        }

        // A WINDOWED to-many (the first page an include or a rendered linkage shows) is
        // BOUNDED rather than materialised whole. With window functions on (the default),
        // ONE native ROW_NUMBER/COUNT OVER query fetches only ~limit rows per parent and
        // the real per-parent total. The inner scoped query carries the criteria filters
        // through the same DQL filter executor the endpoint runs, and the related type's
        // query extensions narrow it. Window functions off routes to the per-parent
        // bounded fallback: a loop over the single-parent fetch, each a real LIMIT. A
        // PLAIN include (no window, a relation declared withoutPagination()) keeps the
        // materialise-and-partition fast path below.
        // A CURSOR window is boundaryless on an include (no cursor token rides one), so
        // it runs the same single ROW_NUMBER query ordered by the resolved keyset columns
        // and mints each parent's forward cursor. A bounded cursor page (an after/before
        // boundary) keeps the per-parent keyset loop the related endpoint runs.
        // A window with no requested or default order cuts the members in the order a
        // lazy load of the collection gives them: the association's mapped orderBy.
        if ($criteria->window !== null) {
            $criteria = $this->withMappedOrder($criteria, $metadata, $property);
        }

        if ($criteria->window instanceof CursorWindow) {
            $window = $criteria->window;
            // A window that can't order by a custom sort's expression reads per parent.
            if ($this->windowFunctions && $window->after === null && $window->before === null) {
                $batch = $this->windowedBatch->fetchCursor($parentType, $parents, $relatedType, $relatedClass, $relation, $criteria, $window, $this->relatedExtensions($relatedType, $request));
                if ($batch !== null) {
                    return $batch;
                }
            }

            return $this->fetchWindowedBatchPerParent($parentType, $parents, $relatedType, $relation, $criteria, $request);
        }

        if ($criteria->window instanceof OffsetWindow) {
            if ($this->windowFunctions) {
                $batch = $this->windowedBatch->fetch($parentType, $parents, $relatedType, $relatedClass, $relation, $criteria, $this->relatedExtensions($relatedType, $request));
                if ($batch !== null) {
                    return $batch;
                }
            }

            return $this->fetchWindowedBatchPerParent($parentType, $parents, $relatedType, $relation, $criteria, $request);
        }

        $scope = $this->relationScope->scopeBatchToParents($relatedClass, $parents, $relation);
        $builder = $scope->builder;

        // Apply the related type's query extensions ON the related entity, never the
        // query root. For the inverse-FK shape the root IS the related entity, so the
        // extensions apply to the builder as the unbatched path does. For the pair shape
        // the query roots on the PARENT (the related entity is a join alias), so an
        // extension reading $builder->getRootAliases()[0] would scope the parent — the
        // wrong entity; instead the extension constraint is built on a related-rooted
        // subquery and the pair query's related membership is filtered to it, so a
        // soft-delete / tenant / published-only related extension excludes the right
        // members exactly as the related-rooted unbatched fetch does.
        $builder = $this->applyRelatedBatchExtensions($builder, $scope, $relatedType, $request);

        // Apply the related vocabulary on the scope's related alias (the query root for
        // the inverse-FK shape, the join alias for the parent-rooted shape), so the
        // filters/sorts land on the related entity exactly as the per-parent fetch does.
        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler, $scope->relatedAlias);

        // With no requested or default order, the members come in the order a lazy load
        // of the collection would give them: the association's mapped orderBy.
        if ($criteria->queryParameters->sort === [] && $criteria->defaultSort === []) {
            foreach ($this->mappedOrderBy($metadata, $property) as $field => $direction) {
                $builder->addOrderBy(\sprintf('%s.%s', $scope->relatedAlias, $field), $direction);
            }
        }

        // Members tied on every sort column come in id order. The query rooted on the
        // related entity takes its tiebreak in its ids query; the pair query, rooted on the
        // parent, takes it here.
        if ($scope->relatedClass !== null) {
            $this->idsFirst->tiebreakById($builder, $this->entityManager->getClassMetadata($scope->relatedClass), $scope->relatedAlias);
        }

        // Materialize the scoped rows once, then partition by parent — Approach B's
        // single round-trip.
        $partitions = $this->partitionByParent($builder, $scope, $parentType, $relatedType, $request);

        // Window each parent's partition through the shared executor. The whole set is
        // already in PHP, so the closures slice/count the partition with no query —
        // a counted batch (the include path's `wantsCount: $relation->isCountable()`,
        // set by the RelationshipWindowBatcher) counts the partition size, a count-free
        // one probes it limit+1, identical to fetchRelatedCollection()'s tail.
        $results = [];
        foreach ($partitions as $wireId => $members) {
            $results[$wireId] = $this->windowExecutor->run(
                $criteria->window,
                countable: $criteria->wantsCount,
                all: static fn(): array => $members,
                count: static fn(): int => \count($members),
                page: static fn(int $offset, int $limit): array => \array_slice($members, $offset, $limit),
                probe: static fn(int $offset, int $limit): array => \array_slice($members, $offset, $limit),
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * The window-functions-off fallback for a windowed to-many include:
     * a per-parent BOUNDED loop over the proven single-parent
     * {@see fetchRelatedCollection()}, assembled into a {@see RelatedBatch} keyed by
     * parent wire id. Each call pushes down a REAL `LIMIT`/`OFFSET` (a countable relation
     * counts the pre-window total, a non-countable one probes limit+1 count-free) and
     * applies the criteria filters/sorts AND the related type's query extensions through
     * the same DQL path the related-collection endpoint runs — so it is witness-correct
     * by construction (it IS the per-parent twin the in-memory witness mirrors) and
     * BOUNDED (M queries, each a LIMIT, never the whole-set materialise the 6a batch ran).
     * With window functions on, the native batch serves every windowed include in ONE
     * bounded query instead.
     *
     * @param list<object> $parents
     */
    private function fetchWindowedBatchPerParent(
        string $parentType,
        array $parents,
        string $relatedType,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $parentMetadata = $this->entityManager->getClassMetadata($parents[0]::class);
        $encoder = $this->idEncoders->encoderFor($parentType);

        $results = [];
        foreach ($parents as $parent) {
            $wireId = $this->parentWireId($parentType, $parent, $parentMetadata);
            if ($wireId === null) {
                continue;
            }

            $results[$wireId] = $this->fetchRelatedCollection($relatedType, $parent, $relation, $criteria, $request);
        }

        return new RelatedBatch($results);
    }

    /**
     * The to-one include arm of {@see fetchRelatedCollectionBatch()}:
     * the successor to ShipMonk's to-one preload (one `WHERE id IN (:targetIds)` over the
     * page's distinct target ids — ONE query for the level, matching ShipMonk's budget).
     * It reads each parent's target id directly off the already-managed parent (a Doctrine
     * proxy exposes its identifier WITHOUT initialising it, so no extra round-trip), loads
     * the distinct targets in ONE id-IN query keyed by id, and partitions each parent to a
     * 0-or-1 {@see CollectionResult} keyed by the parent's wire id — so the orchestrator
     * writes back `items[0] ?? null` onto the to-one column.
     *
     * Reading the target off the managed parent (rather than a scalar `IDENTITY()`
     * projection query) keeps the to-one level at ONE store round-trip — the id-IN load —
     * matching the retired ShipMonk preload's budget and so the nested include bound.
     *
     * A to-one include carries no filter/sort/window (the fast path), so no criteria is
     * applied; the related type's query extensions still apply to the id-IN load so a
     * soft-delete / tenant / published-only target is excluded exactly as a lazy load
     * would be (a parent whose target the extension hides then renders `data: null`, the
     * same lazy result).
     *
     * @param list<object> $parents
     * @param class-string $relatedClass
     */
    private function fetchToOneBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        string $relatedClass,
        ?JsonApiRequestInterface $request,
    ): RelatedBatch {
        $property = $relation->column() ?? $relation->name();
        $parentMetadata = $this->entityManager->getClassMetadata($parents[0]::class);
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $encoder = $this->idEncoders->encoderFor($parentType);

        // Read each parent's target reference + its id off the managed parent. A Doctrine
        // proxy carries its identifier, so reading the FK id never initialises the target
        // (no extra round-trip) — the ShipMonk "read the reference id" shape. A parent
        // whose to-one is null carries no target.
        $parentTargetId = [];
        $targetIds = [];
        foreach ($parents as $parent) {
            // A parent reached through a lazy hop may be an uninitialised proxy, whose
            // association property is not populated until it loads.
            $this->entityManager->initializeObject($parent);

            $wireId = $this->parentWireId($parentType, $parent, $parentMetadata);
            if ($wireId === null) {
                continue;
            }

            $targetId = $this->toOneTargetId($parent, $property, $relatedMetadata);
            $parentTargetId[$wireId] = $targetId;
            if ($targetId !== null) {
                $targetIds[$targetId] = $targetId;
            }
        }

        $targetsById = $this->loadToOneTargets($relatedClass, $relatedMetadata, $relation->relatedTypes()[0] ?? $parentType, \array_values($targetIds), $request);

        // Partition each parent to its single target (0-or-1 members), keyed by wire id.
        $results = [];
        foreach ($parentTargetId as $wireId => $targetId) {
            $target = $targetId !== null ? ($targetsById[$targetId] ?? null) : null;
            $results[$wireId] = new CollectionResult($target !== null ? [$target] : []);
        }

        return new RelatedBatch($results);
    }

    /**
     * The wire id of a managed `$parent` (encoded when the parent type declares an
     * encoder), or null when it has no single identifier.
     *
     * @param \Doctrine\ORM\Mapping\ClassMetadata<object> $parentMetadata
     */
    private function parentWireId(string $parentType, object $parent, \Doctrine\ORM\Mapping\ClassMetadata $parentMetadata): ?string
    {
        return $this->keys->wireIdOf($parentType, $parentMetadata, $parent);
    }

    /**
     * The id key ({@see DoctrineIdentifiers::key()}) of a to-one target read off the
     * managed `$parent` WITHOUT initialising it (a Doctrine proxy exposes its identifier),
     * or null when the to-one is unset. Reads the association value via the parent
     * metadata's reflection, then the target's id via the related metadata — a proxy
     * returns its id field without a database round-trip.
     *
     * @param \Doctrine\ORM\Mapping\ClassMetadata<object> $relatedMetadata
     */
    private function toOneTargetId(object $parent, string $property, \Doctrine\ORM\Mapping\ClassMetadata $relatedMetadata): ?string
    {
        $reflection = $this->entityManager->getClassMetadata($parent::class)->getReflectionProperty($property);
        if ($reflection === null || !$reflection->isInitialized($parent)) {
            return null;
        }

        $target = $reflection->getValue($parent);
        if (!\is_object($target)) {
            return null;
        }

        return $this->ids->key($relatedMetadata, $this->ids->valueOf($relatedMetadata, $target));
    }

    /**
     * Loads the to-one targets of `$relatedClass` for the distinct `$targetIds` in ONE
     * id-IN query, applying the related type's {@see DoctrineExtensionInterface}s so a
     * scoped target (soft-deleted / un-tenant / unpublished) is excluded exactly as a
     * lazy load would exclude it, keyed by storage id. Empty when there are no target ids.
     *
     * @param class-string                  $relatedClass
     * @param \Doctrine\ORM\Mapping\ClassMetadata<object> $relatedMetadata
     * @param list<mixed>                   $targetIds
     *
     * @return array<string, object> `storageId => target`
     */
    private function loadToOneTargets(
        string $relatedClass,
        \Doctrine\ORM\Mapping\ClassMetadata $relatedMetadata,
        string $relatedType,
        array $targetIds,
        ?JsonApiRequestInterface $request,
    ): array {
        if ($targetIds === []) {
            return [];
        }

        $builder = $this->entityManager
            ->getRepository($relatedClass)
            ->createQueryBuilder(self::ROOT_ALIAS)
            ->where(DoctrineIdentifiers::path($relatedMetadata, self::ROOT_ALIAS) . ' IN (:jsonapi_target_ids)');
        $this->ids->bindList($builder, 'jsonapi_target_ids', $relatedMetadata, $targetIds);

        $builder = $this->extend($builder, new ExtensionContext($relatedType, QueryPurpose::FetchRelatedCollection, $request, aliases: ExtensionAliases::of($builder)));

        $loaded = $builder->getQuery()->getResult();
        \assert(\is_array($loaded));

        $targetsById = [];
        foreach ($loaded as $entity) {
            if (!\is_object($entity)) {
                continue;
            }
            $key = $this->ids->key($relatedMetadata, $this->ids->valueOf($relatedMetadata, $entity));
            if ($key !== null) {
                $targetsById[$key] = $entity;
            }
        }

        return $targetsById;
    }

    /**
     * Whether `$relation` is a real, single-identifier Doctrine association on the
     * `$parent`'s entity that {@see fetchRelatedCollectionBatch()} can batch — the
     * provider-side opt-out, replacing the retired preloader's
     * pre-call guards. Lazy (an empty batch) when the column is not an association (a
     * computed/`extractUsing` value, or an alias that is not the association name) or
     * the target carries a composite identifier (the batch id-loads by a single id).
     */
    /**
     * The `orderBy` mapped on a to-many association, field to direction. The mapping is
     * an array on ORM 2 and an object on ORM 3, and no `ClassMetadata` method both share
     * returns it.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return array<string, string>
     */
    private function mappedOrderBy(ClassMetadata $metadata, string $property): array
    {
        $orderBy = $this->mappingOrderBy($metadata->getAssociationMapping($property));

        $order = [];
        foreach (\is_array($orderBy) ? $orderBy : [] as $field => $direction) {
            if (!\is_string($field)) {
                continue;
            }

            // Newer ORM 3 releases normalise the direction to PHP 8.6's `\SortDirection`.
            $descending = $direction instanceof \UnitEnum
                ? $direction->name === 'Descending'
                : \is_string($direction) && \strtoupper($direction) === 'DESC';
            $order[$field] = $descending ? 'DESC' : 'ASC';
        }

        return $order;
    }

    /**
     * `$criteria` ordered by the association's mapped orderBy when it requests no sort and
     * has no default order, so a page of the relation holds the members a lazy load of
     * the collection would list first.
     *
     * @param ClassMetadata<object> $metadata the parent's metadata
     */
    private function withMappedOrder(CollectionCriteria $criteria, ClassMetadata $metadata, string $property): CollectionCriteria
    {
        if ($criteria->queryParameters->sort !== [] || $criteria->defaultSort !== []) {
            return $criteria;
        }

        $sorts = [];
        $directives = [];
        foreach ($this->mappedOrderBy($metadata, $property) as $field => $direction) {
            $sort = new SortByField('__jsonapi_mapped_' . $field, $field);
            $sorts[] = $sort;
            $directives[] = new SortDirective($sort, $direction === 'DESC');
        }

        if ($directives === []) {
            return $criteria;
        }

        return new CollectionCriteria(
            $criteria->queryParameters,
            $criteria->filters,
            [...$criteria->sorts, ...$sorts],
            $criteria->window,
            $directives,
            $criteria->aliasOf,
            $criteria->wantsCount,
            $criteria->request,
            $criteria->paths,
            $criteria->identifiersOnly,
        );
    }

    private function mappingOrderBy(mixed $mapping): mixed
    {
        if (\is_array($mapping)) {
            return $mapping['orderBy'] ?? null;
        }

        return \is_object($mapping) && \property_exists($mapping, 'orderBy') ? $mapping->orderBy : null;
    }

    private function isBatchableAssociation(object $parent, RelationInterface $relation): bool
    {
        $property = $relation->column() ?? $relation->name();
        $metadata = $this->entityManager->getClassMetadata($parent::class);

        if (!$metadata->hasAssociation($property)) {
            return false;
        }

        return !$this->entityManager->getClassMetadata($metadata->getAssociationTargetClass($property))->isIdentifierComposite;
    }

    /**
     * Applies the related type's {@see DoctrineExtensionInterface}s to the batched scope's
     * query, ON the related entity in BOTH shapes — the divergence the unbatched
     * {@see fetchRelatedCollection()} avoids because its query is always related-rooted.
     *
     *  - **Inverse-FK shape** ({@see BatchScope::$relatedClass} null) — the related entity
     *    IS the query root, so each extension applies to the builder directly, reading
     *    `$builder->getRootAliases()[0]` (the related root) exactly as the unbatched path
     *    does.
     *  - **Pair shape** ({@see BatchScope::$relatedClass} set) — the query roots on the
     *    PARENT, so an extension applied to the builder would scope the PARENT (its root
     *    alias), not the related members. Instead each extension applies to a fresh
     *    related-ROOTED subquery builder (whose root alias IS the related entity, so the
     *    contract holds), and the pair query's related membership is constrained `IN` the
     *    extension-narrowed related ids — so a soft-delete / tenant / published-only related
     *    extension excludes the right members, matching the related-rooted unbatched fetch.
     *    With no related extension the subquery is never built and the
     *    pair query is unchanged.
     */
    private function applyRelatedBatchExtensions(QueryBuilder $builder, BatchScope $scope, string $relatedType, ?JsonApiRequestInterface $request): QueryBuilder
    {
        return $this->relatedExtensions($relatedType, $request)->scope(
            $builder,
            $scope->relatedAlias,
            $scope->relatedIdField === null ? null : $scope->relatedClass,
        );
    }

    /**
     * The related type's extensions for a batched read made for `$request`.
     */
    private function relatedExtensions(string $relatedType, ?JsonApiRequestInterface $request): RelatedExtensions
    {
        return new RelatedExtensions($this->entityManager, $this->appliedExtensionsFor($relatedType), $relatedType, $request);
    }

    /**
     * Materializes the batched scope's result and groups the related entities by their
     * parent's WIRE id (Approach B's PHP partition), per the scope's shape
     * ({@see BatchScope}). The inverse-FK shape's rows hydrate
     * `[0 => relatedEntity, 'jsonapi_parent_id' => parentStorageId]` (one related entity
     * per row, keyed by the projected scalar). The pair shape's rows are scalar
     * `(parentId, relatedId)` pairs — the distinct related entities are loaded by id in
     * ONE further IN-query and re-associated per pair, preserving order (see
     * {@see partitionPairs()}). Either way the parent storage id maps to the wire id the
     * partition keys on (encoded when the parent type declares an id encoder) so the
     * keys match {@see countRelated()} and {@see RelatedBatch}.
     *
     * @return array<string, list<object>> `parentWireId => related entities`, request order preserved per parent
     */
    private function partitionByParent(QueryBuilder $builder, BatchScope $scope, string $parentType, string $relatedType, ?JsonApiRequestInterface $request): array
    {
        $encoder = $this->idEncoders->encoderFor($parentType);
        $parentMetadata = $this->entityManager->getClassMetadata($this->entityClassFor($parentType));

        if ($scope->relatedClass !== null && $scope->relatedIdField !== null) {
            return $this->partitionPairs($builder, $scope->relatedClass, $relatedType, $parentType, $parentMetadata, $request);
        }

        // A member an extension's join repeats is kept once per parent, first where it falls.
        $rows = $this->idsFirst->rows($builder, $this->includeLoader($relatedType, $request, QueryPurpose::FetchRelatedCollection));
        $wireIdOf = $this->keys->reader($parentType, $parentMetadata, \array_map(static fn(array $row): mixed => $row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null, $rows));

        return IdsFirstQuery::firstOccurrencesBy(
            $rows,
            static fn(array $row): ?string => $wireIdOf($row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null),
        );
    }

    /**
     * The pair shape's partition (the owning-side / many-to-many path): the scalar
     * `(parentId, relatedId)` pairs are materialized (no entity dedup, so the
     * filtered/ordered membership is exact), the DISTINCT related ids are loaded as
     * managed entities in ONE IN-query keyed by id, and each pair is re-associated to
     * its parent's partition in the query's order. Two scalar+load queries, still O(N)
     * per relation.
     *
     * The id load runs the related type's extensions under
     * {@see QueryPurpose::IncludeHydration}. The pair query already scoped the ids, so a
     * filtering extension that applies again changes nothing, and a fetch-join extension
     * can opt in to load what the included rows render in the same query.
     *
     * @param class-string           $relatedClass
     * @param ClassMetadata<object>  $parentMetadata
     *
     * @return array<string, list<object>> `parentWireId => related entities`, query order preserved per parent
     */
    private function partitionPairs(
        QueryBuilder $builder,
        string $relatedClass,
        string $relatedType,
        string $parentType,
        ClassMetadata $parentMetadata,
        ?JsonApiRequestInterface $request,
    ): array {
        /** @var list<array<string, mixed>> $pairs */
        $pairs = $builder->getQuery()->getResult();
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);

        // Load the distinct related entities by id and re-associate each ordered pair to
        // its parent's partition.
        $wireIdOf = $this->keys->reader($parentType, $parentMetadata, \array_map(static fn(array $row): mixed => $row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null, $pairs));

        return IdsFirstQuery::firstOccurrencesBy(
            $this->idsFirst->attach(
                $pairs,
                $relatedMetadata,
                [$relatedMetadata->getSingleIdentifierFieldName() => BatchScope::RELATED_DISCRIMINATOR_ALIAS],
                $this->includeLoader($relatedType, $request, QueryPurpose::IncludeHydration),
            ),
            static fn(array $row): ?string => $wireIdOf($row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null),
        );
    }

    /**
     * The batched, pushed-down cardinality of `$relation` for a page of parents. ONE grouped
     * query rooted on the PARENT entity joins the
     * related collection and counts it per parent —
     *
     *     SELECT parent.<id>, COUNT(related.<relatedId>)
     *     FROM <ParentEntity> parent
     *     LEFT JOIN parent.<property> related
     *     WHERE parent.<id> IN (:pageIds)
     *     GROUP BY parent.<id>
     *
     * — so a collection render counts every parent's relation in a single query, no
     * N+1. The `LEFT JOIN` keeps a parent with an empty relation in the result (a
     * `0` count). Rooting on the parent (not the related entity, as
     * {@see fetchRelatedCollection()} does) lets the `GROUP BY` fan the count across
     * the whole page in one statement; the membership semantics are identical (the
     * same backing association). The map is keyed by each parent's wire id (encoded
     * when the parent type declares an id encoder), so the batcher resolves a count
     * back to its parent object at render time.
     *
     * The count is over the relation's **filtered** set: `$criteria`'s filters are
     * applied on the `related` JOIN alias via the shared alias-aware
     * {@see CriteriaApplier} (the count passes `related` as the default alias, so a
     * related filter lands on the join, not the `parent` root).
     * Because an `andWhere` on a `LEFT JOIN` drops a parent with no matching member,
     * the grouped result OMITS such a parent; so the page is **zero-filled** — every
     * parent is seeded to `0` first, then the query rows overlay it — restoring a
     * filtered-out parent to `0`, matching the in-memory witness. With an empty
     * criteria (the common no-relatedQuery case) no predicate is added and the count
     * is raw membership unchanged; the zero-fill is then idempotent (every parent has
     * a row). A relationship filter ({@see WhereHas}, {@see WhereDoesntHave},
     * {@see \haddowg\JsonApi\Resource\Filter\WhereThrough}) correlates its `EXISTS`
     * to the `related` alias it is applied on, so it tests each counted member.
     *
     * A polymorphic to-many is the same boundary as
     * {@see fetchRelatedCollection()}: its members span entity classes, so there is
     * no single related entity to count — it throws (supply a custom provider).
     *
     * @param list<object> $parents
     *
     * @return array<string, int>
     *
     * @throws \haddowg\JsonApi\Exception\FilterParamUnrecognized when a relatedQuery filter key is not declared
     */
    public function countRelated(
        string $type,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        if (\count($relation->relatedTypes()) > 1) {
            throw $this->polymorphicToManyRefused($relation, 'a count', 'one grouped COUNT');
        }

        if ($parents === []) {
            return [];
        }

        $foreignKey = $this->foreignKeyOf($relation);
        $keyed = $foreignKey !== null ? $this->foreignKeyParents($type, $parents) : null;
        if ($foreignKey !== null && $keyed !== null) {
            return $this->countByForeignKey($relation->relatedTypes()[0] ?? $type, $relation, $foreignKey, $keyed, $criteria, $request);
        }

        $ownerType = $relation->relatedTypes()[0] ?? $type;
        if ($relation instanceof BelongsToMany && $relation->isInverse() && $this->supportsPivot($ownerType, $relation)) {
            return $this->countInverse($type, $parents, $relation, $ownerType, $criteria, $request);
        }

        $parentClass = $this->entityClassFor($type);
        $parentMetadata = $this->entityManager->getClassMetadata($parentClass);
        $parentIdField = $parentMetadata->getSingleIdentifierFieldName();
        $property = $relation->column() ?? $relation->name();

        // Map each parent's storage id back to its wire id; the IN-clause binds the
        // storage ids, the result keys by the wire id.
        $encoder = $this->idEncoders->encoderFor($type);
        $storageToWire = [];
        foreach ($parents as $parent) {
            $storageKey = $this->ids->valueOf($parentMetadata, $parent);
            $key = $this->ids->key($parentMetadata, $storageKey);
            $wireId = $this->keys->wireIdOf($type, $parentMetadata, $parent);
            if ($key === null || $wireId === null) {
                continue;
            }

            $storageToWire[$key] = $wireId;
        }

        if ($storageToWire === []) {
            return [];
        }

        $relatedType = $relation->relatedTypes()[0] ?? null;
        $parentIds = \array_keys($storageToWire);

        // A pivot-backed belongsToMany counts the ASSOCIATION-entity rows per parent
        // (so duplicate membership counts each row), grouped over the association
        // entity's parent FK — not the parent's own property, which is not a Doctrine
        // association for a through-entity pivot. A plain to-many counts the related
        // members via a left join on the parent property. Either way `$criteria`'s
        // filters land on the related members so the count reflects the relation's
        // filtered set; an empty criteria adds no predicate, so the
        // common no-filter count is the unchanged grouped query.
        if ($relatedType !== null && $this->supportsPivot($relatedType, $relation)) {
            $builder = $this->pivotCountQuery($relation, $parents[0], $relatedType, $parentIds, $criteria);
            $association = $this->pivotAssociation($relation, $parents[0], $this->entityClassFor($relatedType));
            $builder = $this->constrainToExtendedRelated($builder, \sprintf('IDENTITY(pivot.%s)', $association->farProperty), $relatedType, $request);
        } else {
            $memberMetadata = $this->entityManager->getClassMetadata($parentMetadata->getAssociationTargetClass($property));
            $builder = $this->entityManager->createQueryBuilder()
                ->select(\sprintf('%s AS parent_id', DoctrineIdentifiers::path($parentMetadata, 'parent')))
                ->addSelect(\sprintf('COUNT(%s) AS related_count', DoctrineIdentifiers::entity($memberMetadata, 'related')))
                ->from($parentClass, 'parent')
                ->leftJoin(\sprintf('parent.%s', $property), 'related')
                ->where(\sprintf('%s IN (:jsonapi_parent_ids)', DoctrineIdentifiers::path($parentMetadata, 'parent')))
                ->groupBy(\sprintf('parent.%s', $parentIdField));
            $this->ids->bindList($builder, 'jsonapi_parent_ids', $parentMetadata, $parentIds);

            // Apply the relation's relatedQuery filters on the `related` JOIN alias
            // (the default alias the count passes), never the `parent` root.
            $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler, 'related');

            if ($relatedType !== null) {
                $relatedMetadata = $this->entityManager->getClassMetadata($this->entityClassFor($relatedType));
                $builder = $this->constrainToExtendedRelated($builder, DoctrineIdentifiers::path($relatedMetadata, 'related'), $relatedType, $request);
            }
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $builder->getQuery()->getResult();

        // Zero-fill the whole page first: a parent whose filtered related set is empty
        // is dropped from the grouped result by the related-alias `andWhere` (an
        // `andWhere` on a LEFT JOIN excludes the non-matching parent), so seed every
        // parent to 0 and overlay the query rows — restoring a filtered-out parent to a
        // 0 count, matching the in-memory witness. With no filter every parent already
        // has a row, so the overlay is idempotent and the unfiltered count is unchanged.
        $counts = \array_fill_keys(\array_values($storageToWire), 0);

        foreach ($rows as $row) {
            $key = $this->ids->key($parentMetadata, $row['parent_id'] ?? null);
            if ($key === null) {
                continue;
            }
            $wireId = $storageToWire[$key] ?? null;
            if ($wireId === null) {
                continue;
            }
            $count = $row['related_count'] ?? 0;
            $counts[$wireId] = \is_numeric($count) ? (int) $count : 0;
        }

        return $counts;
    }

    /**
     * The distinct owners an inverse relation lists for each of `$parents`, in one grouped
     * query over the link rows joined to the owners, so a row whose owner no longer exists
     * counts nothing. With filters only the one row each owner is listed with counts, since
     * a pivot filter reads that row.
     *
     * @param list<object> $parents
     *
     * @return array<string, int>
     */
    private function countInverse(string $type, array $parents, BelongsToMany $relation, string $ownerType, CollectionCriteria $criteria, JsonApiRequestInterface $request): array
    {
        $ownerClass = $this->entityClassFor($ownerType);
        $association = $this->pivotAssociation($relation, $parents[0], $ownerClass);
        $pivotParents = $this->pivotParents($association, $parents);

        $builder = $this->entityManager->createQueryBuilder()
            ->select(\sprintf('%s AS parent_id', $pivotParents->discriminator('pivot')))
            ->addSelect(\sprintf('COUNT(DISTINCT pivot.%s) AS related_count', $association->farProperty))
            ->from($association->entityClass, 'pivot')
            ->innerJoin($ownerClass, 'related', 'WITH', DoctrineIdentifiers::joins('pivot.' . $association->farProperty, $this->entityManager->getClassMetadata($ownerClass), 'related'))
            ->groupBy('parent_id');
        $pivotParents->scope($builder, 'pivot');
        if (FilterDefaults::apply($criteria->queryParameters->filter, $criteria->filters) !== []) {
            $this->onePivotRowPerMember($builder, $association, $pivotParents);
            $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler, 'related');
        }
        $builder = $this->constrainToExtendedRelated($builder, \sprintf('IDENTITY(pivot.%s)', $association->farProperty), $ownerType, $request);

        /** @var list<array<string, mixed>> $rows */
        $rows = $builder->getQuery()->getResult();

        $wireIds = $pivotParents->wireIds($type);
        $counts = \array_fill_keys($wireIds, 0);
        foreach ($rows as $row) {
            $position = $pivotParents->positionOf($row['parent_id'] ?? null);
            $wireId = $position === null ? null : $wireIds[$position] ?? null;
            if ($wireId !== null) {
                $count = $row['related_count'] ?? 0;
                $counts[$wireId] = \is_numeric($count) ? (int) $count : 0;
            }
        }

        return $counts;
    }

    /**
     * Restricts a count to the related members the related type's query extensions
     * admit, so `?withCount` totals the same set the related endpoint serves. The extensions
     * build on a related-rooted subquery, as their contract
     * expects, and `$memberExpr` (the counted member's id) is constrained `IN` it.
     */
    private function constrainToExtendedRelated(QueryBuilder $builder, string $memberExpr, string $relatedType, ?JsonApiRequestInterface $request): QueryBuilder
    {
        $extensions = $this->extensionsFor($relatedType);
        if ($extensions === []) {
            return $builder;
        }

        $relatedClass = $this->entityClassFor($relatedType);
        $subAlias = 'jsonapi_count_related';
        $sub = $this->entityManager
            ->getRepository($relatedClass)
            ->createQueryBuilder($subAlias)
            ->select(DoctrineIdentifiers::path($this->entityManager->getClassMetadata($relatedClass), $subAlias));

        $sub = $this->extend($sub, new ExtensionContext($relatedType, QueryPurpose::FetchRelatedCollection, $request, aliases: ExtensionAliases::share($builder, $sub)));

        $merged = $builder->getParameters();
        foreach ($sub->getParameters() as $parameter) {
            $merged->add($parameter);
        }
        $builder->setParameters($merged);

        return $builder->andWhere($builder->expr()->in($memberExpr, $sub->getDQL()));
    }

    /**
     * Whether the single related object of a monomorphic to-one survives `$criteria`'s
     * filters: a cheap `SELECT 1 FROM <relatedClass> related WHERE
     * related.<idField> = :id` probe with the shared {@see CriteriaApplier} driving the
     * {@see DoctrineFilterHandler} (so column/operator/cast semantics match the to-many
     * endpoint exactly), `setMaxResults(1)`, returning whether a row survived. Read-only —
     * no flush. The related type's query extensions apply so a scoped target
     * (soft-deleted / un-tenant / unpublished) reports a no-match exactly as a lazy load
     * would hide it.
     */
    public function relatedToOneMatches(
        string $relatedType,
        object $related,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): bool {
        $relatedClass = $this->entityClassFor($relatedType);
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $targetId = $this->ids->toPhp($relatedMetadata, $this->ids->valueOf($relatedMetadata, $related));
        if ($targetId === null) {
            return false;
        }

        $builder = $this->entityManager
            ->getRepository($relatedClass)
            ->createQueryBuilder(self::ROOT_ALIAS)
            ->andWhere(DoctrineIdentifiers::path($relatedMetadata, self::ROOT_ALIAS) . ' = :jsonapi_to_one_id');
        $this->ids->bind($builder, 'jsonapi_to_one_id', $relatedMetadata, $targetId);

        $builder = $this->extend($builder, new ExtensionContext($relatedType, QueryPurpose::FetchRelatedCollection, $request, aliases: ExtensionAliases::of($builder)));

        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler);

        $builder->setMaxResults(1);

        return $builder->getQuery()->getOneOrNullResult() !== null;
    }

    /**
     * The batched to-one match over a page of parents: ONE
     * `SELECT related.<idField> … WHERE related.<idField> IN (:targetIds) AND <filters>`
     * query over the page's distinct to-one target ids (projected off each managed parent
     * with no proxy init, reusing {@see toOneTargetId()}/{@see parentWireId()}), then the
     * surviving id set is intersected per parent — O(1) store round-trips per relation,
     * not per parent. A parent whose to-one is `null` is a no-match (`false`) with no
     * query contribution. The related type's query extensions apply on the id-IN load so a
     * scoped target reports a no-match exactly as a lazy load would hide it.
     *
     * @param list<object> $parents
     *
     * @return array<string, bool>
     */
    public function relatedToOneMatchesBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        if ($parents === []) {
            return [];
        }

        $relatedType = $relation->relatedTypes()[0] ?? $parentType;
        $relatedClass = $this->entityClassFor($relatedType);
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);

        $property = $relation->column() ?? $relation->name();
        $parentMetadata = $this->entityManager->getClassMetadata($parents[0]::class);
        $encoder = $this->idEncoders->encoderFor($parentType);

        // Project each parent's to-one target id off the managed parent (a proxy exposes
        // its identifier without initialising — no round-trip), keyed by parent wire id. A
        // parent with a null to-one carries no target.
        $parentTargetId = [];
        $targetIds = [];
        foreach ($parents as $parent) {
            // A parent reached through a lazy hop may be an uninitialised proxy, whose
            // association property is not populated until it loads.
            $this->entityManager->initializeObject($parent);

            $wireId = $this->parentWireId($parentType, $parent, $parentMetadata);
            if ($wireId === null) {
                continue;
            }

            $targetId = $this->toOneTargetId($parent, $property, $relatedMetadata);
            $parentTargetId[$wireId] = $targetId;
            if ($targetId !== null) {
                $targetIds[$targetId] = $targetId;
            }
        }

        $survivingIds = $this->matchingToOneTargetIds($relatedClass, $relatedType, $criteria, \array_values($targetIds), $request);

        $matches = [];
        foreach ($parentTargetId as $wireId => $targetId) {
            $matches[$wireId] = $targetId !== null && isset($survivingIds[$targetId]);
        }

        return $matches;
    }

    /**
     * The set of `$targetIds` that survive `$criteria`'s filters, as an id-key `=> true`
     * lookup ({@see DoctrineIdentifiers::key()}), loaded in ONE `SELECT related.<idField> … WHERE related.<idField> IN
     * (:ids) AND <filters>` query driving the shared {@see DoctrineFilterHandler} (so the
     * filter semantics match the single probe and the to-many endpoint). Empty when there
     * are no target ids. The related type's query extensions apply too.
     *
     * @param class-string  $relatedClass
     * @param list<mixed>   $targetIds
     *
     * @return array<string, true>
     */
    private function matchingToOneTargetIds(
        string $relatedClass,
        string $relatedType,
        CollectionCriteria $criteria,
        array $targetIds,
        ?JsonApiRequestInterface $request,
    ): array {
        if ($targetIds === []) {
            return [];
        }

        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $builder = $this->entityManager
            ->getRepository($relatedClass)
            ->createQueryBuilder(self::ROOT_ALIAS)
            ->select(DoctrineIdentifiers::path($relatedMetadata, self::ROOT_ALIAS))
            ->andWhere(DoctrineIdentifiers::path($relatedMetadata, self::ROOT_ALIAS) . ' IN (:jsonapi_to_one_ids)');
        $this->ids->bindList($builder, 'jsonapi_to_one_ids', $relatedMetadata, $targetIds);

        $builder = $this->extend($builder, new ExtensionContext($relatedType, QueryPurpose::FetchRelatedCollection, $request, aliases: ExtensionAliases::of($builder)));

        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler);

        /** @var list<mixed> $rows */
        $rows = $builder->getQuery()->getScalarResult();

        $surviving = [];
        foreach ($rows as $row) {
            $key = $this->ids->key($relatedMetadata, \is_array($row) ? \reset($row) : $row);
            if ($key !== null) {
                $surviving[$key] = true;
            }
        }

        return $surviving;
    }

    /**
     * The grouped distinct-member count query for a pivot-backed `belongsToMany` over
     * its association entity: roots on the association entity, scopes to the page of
     * parents by the entity's parent-side `ManyToOne` FK, and groups by that FK so each
     * row is `parent_id => COUNT(DISTINCT far member)`.
     *
     * The count is over **distinct far members** (`COUNT(DISTINCT pivot.<farProperty>)`),
     * NOT association rows — so a member joined to the parent by more than one
     * association row (a track at two positions) contributes ONCE. This matches the
     * related-collection endpoint, which groups one row per distinct far member
     * ({@see count()} counts `DISTINCT` too) and renders deduped linkage: the
     * `?withCount` relationship-object total and the endpoint pagination total are the
     * one consistent `total` semantic the contract requires.
     *
     * When `$criteria` carries a related filter (a `relatedQuery` filter on this
     * relation), the far member is joined as `related` and the filter
     * is applied on it, so the distinct-member count reflects the relation's filtered
     * set exactly as the endpoint pages it; with no filter the far join is omitted and
     * the query is the unchanged distinct-member count (the budget is preserved for the
     * common case).
     *
     * @param list<string> $parentIds the parent id keys (the IN-clause binds them)
     */
    private function pivotCountQuery(RelationInterface $relation, object $parent, string $relatedType, array $parentIds, CollectionCriteria $criteria): QueryBuilder
    {
        $relatedClass = $this->entityClassFor($relatedType);
        $association = $this->pivotAssociation($relation, $parent, $relatedClass);

        // Join the parent-side ManyToOne so the count can GROUP BY the parent's id
        // field — DQL cannot GROUP BY an IDENTITY() expression (only a path or a
        // result variable), and grouping by the SELECT alias is not portable.
        $parentClass = $this->entityManager
            ->getClassMetadata($association->entityClass)
            ->getAssociationTargetClass($association->parentProperty);
        $parentMetadata = $this->entityManager->getClassMetadata($parentClass);
        $parentIdField = $parentMetadata->getSingleIdentifierFieldName();

        $builder = $this->entityManager->createQueryBuilder()
            ->select(\sprintf('%s AS parent_id', DoctrineIdentifiers::path($parentMetadata, 'parent')))
            // DISTINCT far members so duplicate membership counts once, matching the
            // endpoint's deduped total and rendered linkage.
            ->addSelect(\sprintf('COUNT(DISTINCT pivot.%s) AS related_count', $association->farProperty))
            ->from($association->entityClass, 'pivot')
            ->innerJoin(\sprintf('pivot.%s', $association->parentProperty), 'parent')
            ->where(\sprintf('%s IN (:jsonapi_parent_ids)', DoctrineIdentifiers::path($parentMetadata, 'parent')))
            ->groupBy(\sprintf('parent.%s', $parentIdField));
        $this->ids->bindList($builder, 'jsonapi_parent_ids', $parentMetadata, $parentIds);

        // A related filter needs the far member to scope against, so join it as
        // `related` (the count's default alias) and apply the filters there — the far
        // join is added ONLY when there is a filter, so the unfiltered count keeps its
        // original distinct-member query and budget.
        if (FilterDefaults::apply($criteria->queryParameters->filter, $criteria->filters) === []) {
            return $builder;
        }

        $builder->innerJoin(\sprintf('pivot.%s', $association->farProperty), 'related');
        // A filter reads the one row the endpoint lists the member with. Where no single
        // id picks that row, the endpoint matches any of them, as DISTINCT does here.
        $this->onePivotRowPerMember($builder, $association, \sprintf('IDENTITY(%1$s.%2$s) = IDENTITY(pivot.%2$s)', self::PIVOT_REPRESENTATIVE_ALIAS, $association->parentProperty));

        return $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler, 'related');
    }

    /**
     * An identified `MorphToMany`'s link rows, queried as the association entity its
     * builder names with `through()` ({@see DoctrineLinkRows}).
     */
    public function queryLinkRows(mixed $parent, MorphToMany $relation, LinkRowQuery $query, JsonApiRequestInterface $request): CollectionResult
    {
        return $this->linkRows->queryLinkRows($parent, $relation, $query, $request);
    }

    /**
     * The keys a batch of parents link through a declared `MorphToMany`, in one key-only
     * read ({@see DoctrineLinkRows}).
     */
    public function linkRowKeys(array $parents, MorphToMany $relation, array $types, JsonApiRequestInterface $request): array
    {
        return $this->linkRows->linkRowKeys($parents, $relation, $types, $request);
    }

    /**
     * A page of parents' link rows for a declared `MorphToMany`, in one read
     * ({@see DoctrineLinkRows}).
     */
    public function linkRowMembers(array $parents, MorphToMany $relation, JsonApiRequestInterface $request): array
    {
        return $this->linkRows->linkRowMembers($parents, $relation, $request);
    }

    // --- pivot (belongsToMany association-entity) collection -------------------

    /**
     * The relation a pivot row holds under `$member`: an association of the relation's
     * association entity, reaching the type that serves its target entity.
     */
    public function pivotRowRelation(PivotRelationInterface $relation, string $parentType, string $member): ?RelationInterface
    {
        return $this->pivotRows->pivotRowRelation($relation, $parentType, $member);
    }

    public function supportsPivot(string $relatedType, RelationInterface $relation): bool
    {
        return $this->pivotAssociations !== null
            && $this->pivotAssociations->isPivotRelation($relation)
            && isset($this->entityClassByType[$relatedType]);
    }

    /**
     * The related collection over the pivot's association entity, in ONE DQL
     * statement. The far (related) entity is the OUTER query root, the association
     * entity is joined as `pivot` correlated on its far-side `ManyToOne` and scoped
     * to the parent by its parent-side `ManyToOne`, and each declared pivot field is
     * selected as a scalar alias:
     *
     *     SELECT resource, pivot.<field1> AS pivot_<field1>, …
     *     FROM <FarEntity> resource
     *     INNER JOIN <AssocEntity> pivot WITH pivot.<farProp> = resource
     *     WHERE pivot.<parentProp> = :jsonapi_parent
     *       [AND <related-entity filters on resource>]   -- root alias, shared handler
     *       [AND <pivot filters on pivot.<field>>]        -- pivot alias, this query
     *     ORDER BY [<pivot/related sorts>]
     *     LIMIT/OFFSET
     *
     * Rooting on the far entity lets the shared {@see CriteriaApplier} +
     * {@see DoctrineFilterHandler}/{@see DoctrineSortHandler} apply the related
     * vocabulary on the root exactly as the plain related collection does; pivot
     * keys are split out and applied on the `pivot` alias here. The scalar pivot
     * fields ride each hydrated row (a "mixed" result: `[0 => farEntity,
     * 'pivot_<field>' => value]`), so the per-member map comes from the same pass —
     * no separate read, no page-shortening, and the window applies per far-entity
     * row so pagination is correct.
     *
     * @return PivotCollectionResult<object>|PivotCursorCollectionResult<object>
     */
    public function fetchRelatedPivotCollection(
        string $relatedType,
        object $parent,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): PivotCollectionResult|PivotCursorCollectionResult {
        [$builder, $load] = $this->listRead($relatedType, QueryPurpose::FetchRelatedCollection, $request, builder: $this->pivotQuery($relatedType, $parent, $relation));

        // A cursor (keyset) window is its own execution — the keyset owns the order
        // (forced NULL=largest + PK tiebreak), so only the FILTERS apply here (the
        // sort-stripped criteria keeps the alias-aware routing, so a pivot filter
        // still lands on the `pivot` join); the pivot twin of runCursor(), mirrored
        // in place over the pivot tail exactly as the offset branches below are.
        if ($criteria->window instanceof CursorWindow) {
            $builder = $this->applier->apply($this->filtersOnly($criteria), $builder, $this->filterHandler, $this->sortHandler);

            return $this->runPivotCursor($builder, $criteria, $criteria->window, $relatedType, $parent, $relation, $load);
        }

        // The criteria already carries the merged related+pivot filter/sort vocab AND
        // the pivot-key→`pivot`-alias routing map (RelationCriteriaFactory populated
        // both for this endpoint), so the shared alias-aware applier owns the WHOLE
        // pivot vocabulary in one pass — related keys on the root, pivot keys on the
        // joined `pivot` alias — replacing the hand-rolled split.
        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler);

        $window = $criteria->window;
        if ($window === null) {
            return $this->pivotResult($this->pivotRows($builder, $load), $relatedType, $relation, null);
        }

        if (!$window instanceof OffsetWindow) {
            throw new \LogicException(\sprintf(
                'The %s can only execute a %s pagination window; got %s.',
                self::class,
                OffsetWindow::class,
                \get_debug_type($window),
            ));
        }

        // The pivot tail stays hand-rolled rather than delegating to the shared
        // WindowExecutor: the executor is generic over OBJECT entities,
        // but a pivot fetch windows over "mixed" rows (each `[0 => farEntity,
        // 'pivot_<field>' => value]`), and the far-entity windowing cannot be separated
        // from the per-member pivot map — they ride the SAME query. So this
        // path mirrors the executor's branches in-place (the same count-free probe /
        // countable count), keeping it behaviour-identical until the pivot row shape is
        // reconciled with the executor's entity contract.
        //
        // Count-free by default: the pivot endpoint counts only when the handler
        // resolved a COUNT for this fetch (`$criteria->wantsCount` — the relation
        // paginator's withCount() author opt-in, or ?withCount=_self_ under a
        // countable() relation; the handler 400s an un-countable `_self_` first).
        // Otherwise it paginates count-FREE: no COUNT runs; the page is over-fetched by
        // one (limit+1) and the surplus far member signals a further page, driving the
        // count-free page's `next` link without a total.
        if (!$criteria->wantsCount) {
            return $this->countFreePivotPage($builder, $window, $relatedType, $relation, $load);
        }

        $total = $this->count($builder, distinct: true);
        $builder->setFirstResult($window->offset)->setMaxResults($window->limit);

        return $this->pivotResult($this->pivotRows($builder, $load), $relatedType, $relation, $total);
    }

    /**
     * The count-free page for a non-countable pivot relation — the count-free branch
     * of the shared {@see WindowExecutor}, mirrored in-place over the pivot query (the
     * executor is generic over object entities, so the pivot's "mixed" rows cannot ride
     * it; see {@see fetchRelatedPivotCollection()}). The window is applied with `LIMIT
     * $limit + 1` (one far member past the page), so the surplus row proves a further
     * page exists without any `COUNT`. The pivot query already keeps one row per
     * distinct far member ({@see onePivotRowPerMember()}), so the over-fetch and slice are
     * over distinct members. The surplus is dropped before the pivot map is built; the
     * result carries a `null` total with {@see PivotCollectionResult::$windowed} true so
     * the handler builds a count-free page.
     *
     * @param \Closure(): QueryBuilder $load
     *
     * @return PivotCollectionResult<object>
     */
    private function countFreePivotPage(
        QueryBuilder $builder,
        OffsetWindow $window,
        string $relatedType,
        RelationInterface $relation,
        \Closure $load,
    ): PivotCollectionResult {
        $builder->setFirstResult($window->offset)->setMaxResults($window->limit + 1);
        // The ids query decides `hasMore` and the slice.
        [$rows, $hasMore] = $this->idsFirst->probe($builder, $load, $window->limit);

        return $this->pivotResult($rows, $relatedType, $relation, total: null, windowed: true, hasMore: $hasMore);
    }

    /**
     * The cursor (keyset) page for a pivot relation — {@see runCursor()} mirrored
     * in place over the pivot tail (the shared {@see WindowExecutor::runCursor()}
     * is generic over OBJECT entities, but a pivot fetch windows over "mixed" rows;
     * see {@see fetchRelatedPivotCollection()}). The keyset spans TWO aliases: a
     * related-resource sort column lives on the far-entity root, a pivot sort
     * column on the `pivot` join — routed via the criteria's `aliasOf` map at
     * SQL-build time (a {@see KeysetColumn} deliberately carries only column +
     * direction), with the association entity's metadata supplying the pivot
     * columns' DBAL types for the boundary binds.
     *
     * Execution is otherwise the primary/related keyset verbatim: resolve the
     * columns (validating `?sort`), check the cursor against them (a stale cursor →
     * 400), force the NULL=largest order + the keyset WHERE, over-fetch `limit+1`,
     * slice, re-orient a backward page, and mint the boundary tokens. The minter
     * reads a root column off the hydrated far entity and a pivot column off the
     * row's `pivot_<field>` scalar (selected by {@see pivotQuery()}; a HIDDEN
     * pivot field in the keyset is selected here just for the mint — it still
     * never renders, {@see pivotResult()} skips it).
     *
     * @param \Closure(): QueryBuilder $load
     *
     * @return PivotCursorCollectionResult<object>
     */
    private function runPivotCursor(
        QueryBuilder $builder,
        CollectionCriteria $criteria,
        CursorWindow $window,
        string $relatedType,
        object $parent,
        RelationInterface $relation,
        \Closure $load,
    ): PivotCursorCollectionResult {
        $relatedClass = $this->entityClassFor($relatedType);
        $metadata = $this->entityManager->getClassMetadata($relatedClass);
        $pkColumn = $metadata->getSingleIdentifierFieldName();

        $columns = $this->resolveKeysetColumns($criteria, $pkColumn);
        $aliasOfColumn = $this->pivotAliasOfColumn($criteria);

        $association = $this->pivotAssociation($relation, $parent, $relatedClass);
        $pivotMetadata = $this->entityManager->getClassMetadata($association->entityClass);

        // page[before] wins over page[after]: a backward page flips every direction
        // (incl. the null bucket) and the after-predicate — see runCursor().
        $backward = $window->before !== null;
        $boundary = $backward ? $window->before : $window->after;
        $orderColumns = $backward
            ? \array_map(static fn(KeysetColumn $c): KeysetColumn => $c->flipped(), $columns)
            : $columns;

        if ($boundary !== null) {
            $parameter = $backward ? 'page[before]' : 'page[after]';
            $this->keysetResolver->assertFresh($boundary, $columns, $parameter);
        }

        // `?withCount=_self_` counts the filtered pivot collection, before the keyset bound.
        $total = $criteria->wantsCount ? $this->count($builder, distinct: true) : null;

        $keyset = new DoctrineKeyset($metadata, self::ROOT_ALIAS, $aliasOfColumn, ['pivot' => $pivotMetadata], $this->sortHandler, $this->ids);
        if ($boundary !== null) {
            $keyset->applyAfter($builder, $boundary, $orderColumns);
        }
        $keyset->orderBy($builder, $orderColumns);
        $keyset->selectCursorValues($builder, $orderColumns);

        // Over-fetch limit+1 in the (possibly flipped) order. The ids query decides the
        // surplus and the slice, and selects every keyset value, pivot columns on the
        // `pivot` join included, so the cursors mint from the values the rows were ordered
        // by even when a member is updated or deleted before its load. A backward page is
        // re-oriented to natural forward order after the slice.
        [$page, $hasSurplus] = $this->idsFirst->probe((clone $builder)->setMaxResults($window->limit + 1), $load, $window->limit);
        if ($backward) {
            $page = \array_reverse($page);
        }

        $minted = $keyset->mint($this->minter, $window, $columns, $page, $hasSurplus);

        // Items + pivot map come from the same sliced rows the tokens were minted
        // off, through the shared row → result builder.
        $pivotPage = $this->pivotResult($page, $relatedType, $relation, null);

        return new PivotCursorCollectionResult(
            $pivotPage->items,
            $pivotPage->pivotMap,
            $minted->cursorBefore,
            $minted->cursorAfter,
            $minted->hasPrevious,
            $minted->hasMore,
            $total,
        );
    }

    /**
     * The keyset column → query-alias routing for the pivot cursor, derived from
     * the criteria's KEY-routed `aliasOf` map at SQL-build time: a declared
     * {@see SortByField} whose key routes to a non-root alias contributes its
     * COLUMN under that alias (a {@see KeysetColumn} carries only column +
     * direction, so the key → column translation happens here). Empty off the
     * pivot path (`aliasOf` is only populated there).
     *
     * @return array<string, string>
     */
    private function pivotAliasOfColumn(CollectionCriteria $criteria): array
    {
        $aliasOfColumn = [];
        foreach ($criteria->sorts as $sort) {
            if (!$sort instanceof SortByField) {
                continue;
            }

            $alias = $criteria->aliasOf[$sort->key()] ?? null;
            if ($alias !== null) {
                $aliasOfColumn[$sort->column] = $alias;
            }
        }

        return $aliasOfColumn;
    }

    /**
     * The pivot map for EVERY member of the parent's pivot relation (no filter, no
     * window) — for the relationship-linkage endpoint, which renders all linkage off
     * the parent.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fetchRelatedPivotMap(
        string $parentType,
        string $relatedType,
        object $parent,
        RelationInterface $relation,
    ): array {
        $builder = $this->pivotQuery($relatedType, $parent, $relation);
        $metadata = $this->entityManager->getClassMetadata($this->entityClassFor($relatedType));
        $encoder = $this->idEncoders->encoderFor($relatedType);
        $idAliases = $this->idsFirst->idAliases($metadata);
        $idAlias = \reset($idAliases);

        // The map needs only each member's id beside its pivot values, so no member loads.
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->idsFirst->idsQuery($builder)->getQuery()->getResult();
        $wireIdOf = $this->keys->reader($relatedType, $metadata, \array_map(static fn(array $row): mixed => $row[$idAlias] ?? null, $rows));
        $map = [];
        foreach ($rows as $row) {
            $wireId = $wireIdOf($row[$idAlias] ?? null);
            if ($wireId !== null) {
                $map[$wireId] = $this->pivotValues($row, $relation);
            }
        }

        return $map;
    }

    /**
     * The whole-association pivot map for a PAGE of parents in ONE DQL statement — the
     * batched twin of {@see fetchRelatedPivotMap()} (no window, no filter), so a
     * primary-resource document whose pivot relation's linkage data renders carries
     * `meta.pivot` without an N+1 of per-parent pivot reads.
     *
     * It scopes the join's parent-side `ManyToOne` to the parent SET (`WHERE
     * pivot.<parentProperty> IN (:parents)`) and projects the parent FK, the far member's
     * own id, joined through the far FK, and the pivot columns as SCALARS, keeping one
     * association row per (parent, far member) pair ({@see onePivotRowPerMember()}) — the
     * per-parent equivalent of the single-parent query's one row per far member (so
     * duplicate membership renders one representative pivot row per member, exactly as
     * the single-parent path does). It
     * does NOT hydrate the far entity: an object result would dedup a far member shared
     * across parents under Doctrine's identity map and lose one parent's row, and the map
     * needs only ids + pivot values. Each row's pivot scalars are cast and keyed by the
     * far member's wire id; the outer map is keyed by the wire id of the parent whose key
     * the row's parent FK holds, in any case (the SERVED `$parentType`'s encoder applied
     * to the parent's own id, matching the parent serializer's `getId()` — the served type is threaded in rather than reverse-resolved from the
     * entity class, which would pick the first-registered type's encoder and diverge for
     * a multi-type-backed entity whose served type carries a different encoder).
     *
     * @param list<object> $parents
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function fetchRelatedPivotMapBatch(
        string $parentType,
        string $relatedType,
        array $parents,
        RelationInterface $relation,
    ): array {
        if ($parents === []) {
            return [];
        }

        $relatedClass = $this->entityClassFor($relatedType);
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $association = $this->pivotAssociation($relation, $parents[0], $relatedClass);
        $pivotParents = $this->pivotParents($association, $parents);

        // Select the parent FK and the far FK as SCALARS (not the far entity object):
        // a "mixed" object result would DEDUP the far entity across rows under Doctrine's
        // identity map, collapsing a far member shared by two parents to a single row and
        // losing one parent's pivot. The map only needs the far member's id + pivot
        // values, not the entity, so a pure scalar projection keeps one row per distinct
        // (parent, far member) pair. Rooted on the association entity directly so both
        // FKs are reachable.
        $builder = $this->entityManager
            ->getRepository($association->entityClass)
            ->createQueryBuilder('pivot')
            ->select(\sprintf('%s AS jsonapi_parent_id', $pivotParents->discriminator('pivot')))
            // The far member's own key, not the pivot's copy of it, which a
            // case-insensitive column may keep in another case.
            ->addSelect(\sprintf('%s AS jsonapi_far_id', DoctrineIdentifiers::path($relatedMetadata, 'far')))
            ->innerJoin($relatedClass, 'far', 'WITH', DoctrineIdentifiers::joins('pivot.' . $association->farProperty, $relatedMetadata, 'far'));
        $pivotParents->scope($builder, 'pivot');
        // One row per distinct (parent, far member) — the per-parent twin of the
        // single-parent query's representative row (see {@see pivotQuery()}). Without an
        // id to pick it by, the rows are grouped, and DQL requires a GROUP BY to name a
        // result/identification variable, so each FK is grouped by its SELECT alias.
        if (!$this->onePivotRowPerMember($builder, $association, $pivotParents)) {
            $builder->groupBy('jsonapi_parent_id')->addGroupBy('jsonapi_far_id');
        }

        foreach (PivotFields::storedFor($relation) as $field) {
            // A hidden pivot field is filterable/sortable but never rendered, so it is
            // not selected (mirrors {@see pivotQuery()}).
            if ($field->isHidden()) {
                continue;
            }
            $builder->addSelect(\sprintf('pivot.%s AS pivot_%s', $field->column() ?? $field->name(), $field->name()));
        }

        /** @var list<array<int|string, mixed>> $rows */
        $rows = $builder->getQuery()->getResult();

        return $this->pivotMapByParent(
            $rows,
            $parentType,
            $pivotParents,
            $relatedType,
            $relation,
        );
    }

    /**
     * Builds the per-parent pivot map from the batched scalar rows: each row is
     * `['jsonapi_parent_id' => parentStorageId, 'jsonapi_far_id' => farStorageId,
     * 'pivot_<field>' => value, …]`. The parent FK finds the parent of `$parents` whose key
     * it holds, keyed by that parent's wire id (the SERVED `$parentType`'s encoder, so the
     * outer key matches the parent serializer's `getId()`); the far id is encoded by the
     * related type's encoder so the inner key matches the linkage identifier. Each
     * declared pivot field is cast exactly as {@see pivotResult()} does.
     *
     * @param list<array<int|string, mixed>> $rows
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function pivotMapByParent(
        array $rows,
        string $parentType,
        PivotParents $parents,
        string $relatedType,
        RelationInterface $relation,
    ): array {
        $pivotFields = PivotFields::byName($relation);
        $relatedEncoder = $this->idEncoders->encoderFor($relatedType);
        $relatedMetadata = $this->entityManager->getClassMetadata($this->entityClassFor($relatedType));
        $parentWireIds = $parents->wireIds($parentType);

        $farWireIdOf = $this->keys->reader($relatedType, $relatedMetadata, \array_map(static fn(array $row): mixed => $row['jsonapi_far_id'] ?? null, $rows));
        $map = [];
        foreach ($rows as $row) {
            $position = $parents->positionOf($row['jsonapi_parent_id'] ?? null);
            $parentWireId = $position === null ? null : $parentWireIds[$position] ?? null;
            $farWireId = $farWireIdOf($row['jsonapi_far_id'] ?? null);
            if ($parentWireId === null || $farWireId === null) {
                continue;
            }

            $values = [];
            foreach ($pivotFields as $name => $field) {
                if ($field->isHidden()) {
                    continue;
                }
                $values[$name] = PivotFields::cast($row['pivot_' . $name] ?? null, $field, $this->outputTimezone?->timezone());
            }

            $map[$parentWireId][$farWireId] = $values;
        }

        return $map;
    }

    /**
     * A page of parents' pivot relation, in one ids query over the association entity and
     * one load of the far members. It is {@see fetchRelatedPivotCollection()} for every
     * parent at once: the same join, filters, extensions and order, scoped to the page with
     * `pivot.<parentProperty> IN (:parents)`, keeping one association row per parent and
     * far member ({@see onePivotRowPerMember()}), so each parent keeps one row per
     * distinct member as the single-parent query does.
     *
     * Each row carries the parent id, the far id and the pivot fields, so a member two
     * parents share keeps both parents' pivot values. A page costs the same queries
     * however many parents it holds.
     *
     * A windowed include (an offset page) wraps the ids query in a per-parent
     * `ROW_NUMBER` window, and a counted one adds the per-parent total, so each parent
     * reads at most a page. A first cursor page is the same window ordered by the keyset.
     * Window functions turned off, a sort a sort arm writes, a counted cursor page or one
     * past a boundary falls back to the single-parent query per parent, as the other
     * windowed batch arms do.
     *
     * @param list<object> $parents
     */
    private function fetchPivotBatch(
        string $parentType,
        array $parents,
        string $relatedType,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $window = $criteria->window;

        if ($window instanceof OffsetWindow) {
            $orderBy = $this->windowSortColumns($criteria, $this->entityManager->getClassMetadata($this->entityClassFor($relatedType)), $sortPaths);
            $batch = $orderBy !== null && $this->windowFunctions && WindowedRelationBatch::readsQueryInternals()
                ? $this->fetchWindowedPivotBatch($parentType, $parents, $relatedType, $relation, $criteria, $window, $orderBy, $request, $sortPaths)
                : null;
            if ($batch !== null) {
                return $batch;
            }
        }

        // A first cursor page, the one an include shows, has no boundary to seek past, so
        // it is the same per-parent window ordered by the keyset.
        if (
            $window instanceof CursorWindow && $window->after === null && $window->before === null
            && !$criteria->wantsCount && $this->windowFunctions && WindowedRelationBatch::readsQueryInternals()
        ) {
            $batch = $this->fetchCursorPivotBatch($parentType, $parents, $relatedType, $relation, $criteria, $window, $request);
            if ($batch !== null) {
                return $batch;
            }
        }

        if ($window !== null) {
            return $this->fetchPivotBatchPerParent($parentType, $parents, $relatedType, $relation, $criteria, $request);
        }

        /** @var list<array<int|string, mixed>> $idRows */
        $idRows = $this->pivotBatchIdsQuery($relatedType, $parents, $relation, $criteria, $request)->getQuery()->getResult();

        $results = [];
        foreach ($this->withFarEntities($this->pivotRowsByParent($idRows, $parentType, $parents, $relation, $relatedType), $relatedType, $request) as $wireId => $rows) {
            $results[$wireId] = $this->pivotResult($rows, $relatedType, $relation, null);
        }

        return new RelatedBatch($results);
    }

    /**
     * The windowed arm of {@see fetchPivotBatch()}: the pivot ids query with only its
     * filters applied, each sort column projected as a `jsonapi_sort_<n>` scalar, wrapped
     * in the per-parent `ROW_NUMBER` window. The window orders by those scalars and then
     * the far id, which is the order the single-parent query returns its rows in.
     * A counted relation caps each parent at the page and reads its total off
     * `COUNT(*) OVER` the parent's distinct members. A count-free one caps at the page
     * plus one and reads the surplus row as `hasMore`. Only the page's far members load.
     * The results match the single-parent query's: a counted page carries its total, a
     * count-free page is windowed with `hasMore`. An {@see OrdersQueryBuilder} sort is
     * projected as its expression, ordered with null as the largest value as the
     * single-parent query orders it, and a sort reaching through relations as the column its
     * scoped joins reach, ordered as the window orders a column. `null` when an expression
     * is one the window query can't take, which the caller reads per parent.
     *
     * @param list<object>                                                     $parents
     * @param list<array{0: string|OrdersQueryBuilder|SortByField, 1: bool}> $orderBy the DQL path of each sort column, or the sort building its expression or reaching through relations, and whether it descends
     * @param FilterPaths|null                                                 $sortPaths the paths a sort reaching through relations reads them with
     */
    private function fetchWindowedPivotBatch(
        string $parentType,
        array $parents,
        string $relatedType,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        OffsetWindow $window,
        array $orderBy,
        JsonApiRequestInterface $request,
        ?FilterPaths $sortPaths = null,
    ): ?RelatedBatch {
        $order = [];
        // A linkage rendered by identifier reads each member's alternate key in the window
        // and its pivot values off the window's row, so no member loads.
        $alternate = $criteria->identifiersOnly ? $this->keys->field($relatedType) : null;
        $sorts = $this->sortHandler;
        $through = static fn(SortByField $sort, QueryBuilder $builder): string => $sortPaths !== null
            ? $sorts->withPaths($sortPaths, static fn(): string => $sorts->keysetExpression($sort, $builder, self::ROOT_ALIAS)->dql)
            : $sorts->keysetExpression($sort, $builder, self::ROOT_ALIAS)->dql;
        $builder = $this->pivotBatchIdsQuery($relatedType, $parents, $relation, $criteria, $request, static function (QueryBuilder $builder) use ($orderBy, &$order, $alternate, $sorts, $through): void {
            foreach ($orderBy as $i => [$path, $descending]) {
                $alias = DoctrineKeyset::windowAlias($i);
                $expression = match (true) {
                    $path instanceof OrdersQueryBuilder => $sorts->queryExpression($path, $builder, self::ROOT_ALIAS)->dqlFor(0),
                    // A sort reaching through relations reads the column its scoped joins reach.
                    $path instanceof SortByField => $through($path, $builder),
                    default => $path,
                };
                $builder->addSelect(\sprintf('%s AS %s', $expression, $alias));
                $order[] = [$alias, $descending, $path instanceof OrdersQueryBuilder];
            }
            if ($alternate !== null) {
                $builder->addSelect(\sprintf('%s.%s AS %s', self::ROOT_ALIAS, $alternate, self::ALTERNATE_KEY_ALIAS));
            }
        });

        $countable = $criteria->wantsCount;
        $rowCap = $window->offset + $window->limit + ($countable ? 0 : 1);
        try {
            $rows = $this->windowRowsInOrder($builder, $order, $rowCap, $countable, nullsLargest: true);
        } catch (QueryException $e) {
            // An order expression the window query can't take is read per parent.
            if (\array_filter($orderBy, static fn(array $column): bool => $column[0] instanceof OrdersQueryBuilder) === []) {
                throw $e;
            }

            return null;
        }
        $byParent = $this->pivotRowsByParent($rows, $parentType, $parents, $relation, $relatedType);

        if ($alternate !== null) {
            return $this->identifiedPivotPages($byParent, $window, $countable, $relatedType, $relation, $alternate);
        }

        // Only the page's members load. A member deleted before its load keeps its row,
        // so the page still counts it for hasMore.
        $pages = $this->withFarEntities(\array_map(static fn(array $rows): array => \array_slice($rows, $window->offset, $window->limit), $byParent), $relatedType, $request);

        $results = [];
        foreach ($byParent as $wireId => $parentRows) {
            if ($countable) {
                $total = $parentRows[0]['total'] ?? 0;
                $results[$wireId] = $this->pivotResult($pages[$wireId], $relatedType, $relation, \is_numeric($total) ? (int) $total : 0);

                continue;
            }

            $hasMore = \count($parentRows) > $window->offset + $window->limit;
            $results[$wireId] = $this->pivotResult($pages[$wireId], $relatedType, $relation, total: null, windowed: true, hasMore: $hasMore);
        }

        return new RelatedBatch($results);
    }

    /**
     * Each parent's window page of `$relation` as {@see IdentifiedMember} values: the
     * member's alternate key, read in the window, and its stored pivot values under their
     * columns as `$row`, which core renders `meta.pivot` from as the members' rows would.
     *
     * @param array<string, list<array<int|string, mixed>>> $byParent
     */
    private function identifiedPivotPages(array $byParent, OffsetWindow $window, bool $countable, string $relatedType, RelationInterface $relation, string $alternate): RelatedBatch
    {
        $relatedMetadata = $this->entityManager->getClassMetadata($this->entityClassFor($relatedType));
        $fields = PivotFields::byName($relation);

        $results = [];
        foreach ($byParent as $wireId => $parentRows) {
            $members = [];
            foreach (\array_slice($parentRows, $window->offset, $window->limit) as $row) {
                $memberId = $this->keys->wireIdOfValue($relatedType, $relatedMetadata, $alternate, $row[self::ALTERNATE_KEY_ALIAS] ?? null);
                if ($memberId === null) {
                    continue;
                }
                $values = [];
                foreach ($fields as $name => $field) {
                    if (!$field->isHidden()) {
                        $values[$field->column() ?? $name] = $row['pivot_' . $name] ?? null;
                    }
                }
                $members[] = new IdentifiedMember($relatedType, $memberId, null, $values);
            }

            if ($countable) {
                $total = $parentRows[0]['total'] ?? 0;
                $results[$wireId] = new CollectionResult($members, total: \is_numeric($total) ? (int) $total : 0, windowed: true);

                continue;
            }

            $results[$wireId] = new CollectionResult($members, total: null, windowed: true, hasMore: \count($parentRows) > $window->offset + $window->limit);
        }

        return new RelatedBatch($results);
    }

    /**
     * The first cursor page of a pivot relation for every parent in one query: the pivot
     * ids query with its filters, each keyset column projected as a `jsonapi_sort_<n>`
     * scalar, wrapped in the per-parent `ROW_NUMBER` window ordered by the keyset (NULL
     * as the largest value), capped at the page plus one. Each parent's forward cursor is
     * minted from its page's last row exactly as {@see runPivotCursor()} mints it, and
     * only the page's far members load.
     * `null` when a keyset column is a custom sort, which the window cannot order by.
     *
     * @param list<object> $parents
     */
    private function fetchCursorPivotBatch(
        string $parentType,
        array $parents,
        string $relatedType,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        CursorWindow $window,
        JsonApiRequestInterface $request,
    ): ?RelatedBatch {
        $relatedClass = $this->entityClassFor($relatedType);
        $metadata = $this->entityManager->getClassMetadata($relatedClass);

        $columns = $this->resolveKeysetColumns($criteria, $metadata->getSingleIdentifierFieldName());

        $aliasOfColumn = $this->pivotAliasOfColumn($criteria);
        $association = $this->pivotAssociation($relation, $parents[0], $relatedClass);
        $keyset = new DoctrineKeyset($metadata, self::ROOT_ALIAS, $aliasOfColumn, ['pivot' => $this->entityManager->getClassMetadata($association->entityClass)], $this->sortHandler, $this->ids);

        $order = [];
        $builder = $this->pivotBatchIdsQuery($relatedType, $parents, $relation, $criteria, $request, static function (QueryBuilder $builder) use ($columns, $keyset, &$order): void {
            foreach ($columns as $i => $column) {
                $alias = DoctrineKeyset::windowAlias($i);
                $keyset->selectAs($builder, $column, $alias);
                $order[] = [$alias, $column->descending];
            }
        });

        try {
            $rows = $this->windowRowsInOrder($builder, $order, $window->limit + 1, false, nullsLargest: true);
        } catch (QueryException $e) {
            // A custom sort's expression the window query can't take is read per parent.
            if (\array_filter($columns, static fn(KeysetColumn $c): bool => $c->sort !== null) === []) {
                throw $e;
            }

            return null;
        }
        $byParent = $this->pivotRowsByParent($rows, $parentType, $parents, $relation, $relatedType);
        $pages = $this->withFarEntities(\array_map(static fn(array $rows): array => \array_slice($rows, 0, $window->limit), $byParent), $relatedType, $request);

        $results = [];
        foreach ($byParent as $wireId => $parentRows) {
            // The cursors mint from the page's rows, a member deleted before its load
            // included; the page's items leave it out.
            $page = $pages[$wireId];
            $minted = $keyset->mint($this->minter, $window, $columns, $page, \count($parentRows) > $window->limit, windowed: true);
            $pivotPage = $this->pivotResult($page, $relatedType, $relation, null);
            $results[$wireId] = new PivotCursorCollectionResult(
                $pivotPage->items,
                $pivotPage->pivotMap,
                $minted->cursorBefore,
                $minted->cursorAfter,
                $minted->hasPrevious,
                $minted->hasMore,
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * The fallback of {@see fetchPivotBatch()}: the single-parent pivot query for each
     * parent.
     *
     * @param list<object> $parents
     */
    private function fetchPivotBatchPerParent(
        string $parentType,
        array $parents,
        string $relatedType,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $association = $this->pivotAssociation($relation, $parents[0], $this->entityClassFor($relatedType));

        $results = [];
        foreach ($this->pivotParents($association, $parents)->wireIds($parentType) as $position => $wireId) {
            $results[$wireId] = $this->fetchRelatedPivotCollection($relatedType, $parents[$position], $relation, $criteria, $request);
        }

        return new RelatedBatch($results);
    }

    /**
     * The order a windowed pivot batch sorts each parent's members by: the requested sort,
     * else the criteria's default order, as the DQL path of each column on its alias and
     * whether it descends. A pivot field's key routes to the `pivot` join through the
     * criteria's `aliasOf`, every other key to the far entity. An unknown requested key is
     * the same `400` the single-parent query raises. An {@see OrdersQueryBuilder}, and a
     * {@see SortByField} reaching through relations, is returned itself, for the window to
     * select its expression on the far entity. Null when any other directive is not a plain
     * {@see SortByField}: a sort arm writes its own ORDER BY, which the window cannot
     * project, so that page reads per parent.
     *
     * A sort reaching through relations comes back resolved against the related type, and
     * `$paths` holds the paths it reads them with, as the applier decides them for the
     * single-parent query: a requested sort through a relation the caller may not read is
     * the same `403`.
     *
     * @param ClassMetadata<object> $relatedMetadata
     *
     * @return list<array{0: string|OrdersQueryBuilder|SortByField, 1: bool}>|null
     */
    private function windowSortColumns(CollectionCriteria $criteria, ClassMetadata $relatedMetadata, ?FilterPaths &$paths = null): ?array
    {
        $paths = null;
        $requested = $criteria->queryParameters->sort;
        $directives = $requested === []
            ? $criteria->defaultSort
            : SortMatcher::directives($requested, $criteria->sorts, $criteria->request);

        // A default naming an undeclared sort fails as it does when the applier runs it.
        foreach ($requested === [] ? $directives : [] as $directive) {
            if (SortMatcher::match($criteria->sorts, $directive->sort->key(), $criteria->request) === null) {
                throw new SortParamUnrecognized($directive->sort->key());
            }
        }

        $columns = [];
        $through = [];
        foreach ($directives as $directive) {
            $sort = $directive->sort;
            if ($sort instanceof OrdersQueryBuilder && !isset($criteria->aliasOf[$sort->key()])) {
                $columns[] = [$sort, $directive->descending];

                continue;
            }
            if ($sort instanceof SortByField && $sort->through !== null) {
                $columns[] = [$sort, $directive->descending];
                $through[\count($columns) - 1] = new KeysetColumn($sort->key(), $directive->descending, $sort);

                continue;
            }
            if (!$sort instanceof SortByField || \str_contains($sort->column, '.')) {
                return null;
            }

            $alias = $criteria->aliasOf[$sort->key()] ?? self::ROOT_ALIAS;
            $path = $alias === self::ROOT_ALIAS && $sort->column === $relatedMetadata->getSingleIdentifierFieldName()
                ? DoctrineIdentifiers::path($relatedMetadata, self::ROOT_ALIAS)
                : $alias . '.' . $sort->column;
            $columns[] = [$path, $directive->descending];
        }

        if ($through !== []) {
            [$resolved, $paths] = $this->applier->keysetColumns($criteria, \array_values($through));
            foreach (\array_keys($through) as $n => $index) {
                $sort = $resolved[$n]->sort;
                \assert($sort instanceof SortByField);
                $columns[$index] = [$sort, $columns[$index][1]];
            }
        }

        return $columns;
    }

    /**
     * The ids query of a page of parents' pivot relation: the far entity rooted at
     * {@see ROOT_ALIAS}, the association entity joined as `pivot` and scoped to the page,
     * keeping one association row per parent and far member
     * ({@see onePivotRowPerMember()}). It selects only scalars: the parent id, the far id
     * and each rendered pivot field. The related type's extensions apply in the
     * {@see ExtensionPhase::Ids} phase, then the criteria: with no `$select`, its filters,
     * order and the id tiebreak, for a read of every member; with one, its filters only,
     * and `$select` adds the values a window orders by. The far members load by id
     * afterwards ({@see withFarEntities()}). {@see pivotQuery()} is its single-parent twin.
     *
     * @param list<object>                    $parents
     * @param ?\Closure(QueryBuilder): void   $select
     */
    private function pivotBatchIdsQuery(string $relatedType, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request, ?\Closure $select = null): QueryBuilder
    {
        $relatedClass = $this->entityClassFor($relatedType);
        $association = $this->pivotAssociation($relation, $parents[0], $relatedClass);
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $pivotParents = $this->pivotParents($association, $parents);

        $builder = $this->entityManager->createQueryBuilder()
            ->select(\sprintf('%s AS %s', $pivotParents->discriminator('pivot'), BatchScope::PARENT_DISCRIMINATOR_ALIAS))
            ->addSelect(\sprintf('%s AS %s', DoctrineIdentifiers::path($relatedMetadata, self::ROOT_ALIAS), BatchScope::RELATED_DISCRIMINATOR_ALIAS))
            ->from($relatedClass, self::ROOT_ALIAS)
            ->innerJoin(
                $association->entityClass,
                'pivot',
                'WITH',
                DoctrineIdentifiers::joins('pivot.' . $association->farProperty, $relatedMetadata, self::ROOT_ALIAS),
            );
        $pivotParents->scope($builder, 'pivot');
        IdsFirstQuery::ownJoin($builder, 'pivot');
        if (!$this->onePivotRowPerMember($builder, $association, $pivotParents)) {
            $builder->groupBy(BatchScope::PARENT_DISCRIMINATOR_ALIAS)
                ->addGroupBy(\sprintf('%s.%s', self::ROOT_ALIAS, $relatedMetadata->getSingleIdentifierFieldName()));
        }

        foreach (PivotFields::storedFor($relation) as $field) {
            if ($field->isHidden()) {
                continue;
            }
            $builder->addSelect(\sprintf('pivot.%s AS pivot_%s', $field->column() ?? $field->name(), $field->name()));
        }

        $builder = $this->extend($builder, new ExtensionContext($relatedType, QueryPurpose::FetchRelatedCollection, $request, aliases: ExtensionAliases::of($builder), phase: ExtensionPhase::Ids));
        if ($select === null) {
            $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler);
            $this->idsFirst->tiebreakById($builder);
        } else {
            $builder = $this->applier->apply($this->filtersOnly($criteria), $builder, $this->filterHandler, $this->sortHandler);
            $select($builder);
        }
        $this->idsFirst->selectScalars($builder, []);

        return $builder;
    }

    /**
     * A pivot window's rows, in `ROW_NUMBER` order, since the outer select of the window
     * carries no ORDER BY ({@see WindowedRelationBatch::windowRows()}).
     *
     * @param list<array{0: string, 1: bool, 2?: bool}> $orderBy
     *
     * @return list<array<int|string, mixed>>
     */
    private function windowRowsInOrder(QueryBuilder $builder, array $orderBy, int $rowCap, bool $countable, bool $nullsLargest = false): array
    {
        $rows = $this->windowedBatch->windowRows($builder, $orderBy, $rowCap, $countable, $nullsLargest);
        \usort($rows, static fn(array $a, array $b): int => (\is_numeric($a['rn'] ?? null) ? (int) $a['rn'] : 0) <=> (\is_numeric($b['rn'] ?? null) ? (int) $b['rn'] : 0));

        return $rows;
    }

    /**
     * Each parent's pivot batch rows, each with its far member loaded by the
     * `jsonapi_related_id` it holds at index 0, or null when it didn't load, in one load
     * with the related type's extensions applied under
     * {@see QueryPurpose::FetchRelatedCollection}, as the pivot query's are.
     *
     * @param array<string, list<array<int|string, mixed>>> $rowsByParent
     *
     * @return array<string, list<array<int|string, mixed>>>
     */
    private function withFarEntities(array $rowsByParent, string $relatedType, ?JsonApiRequestInterface $request): array
    {
        $metadata = $this->entityManager->getClassMetadata($this->entityClassFor($relatedType));

        return $this->idsFirst->attachGroups(
            $rowsByParent,
            $metadata,
            [$metadata->getSingleIdentifierFieldName() => BatchScope::RELATED_DISCRIMINATOR_ALIAS],
            $this->includeLoader($relatedType, $request, QueryPurpose::FetchRelatedCollection),
        );
    }

    /**
     * Builds the load query of a batched related read: a fresh builder rooted on the
     * related entity with its extensions applied for `$purpose` in the
     * {@see ExtensionPhase::Load} phase. A shape whose ids query reports
     * {@see QueryPurpose::FetchRelatedCollection} loads under it too; the pair shape's load
     * is {@see QueryPurpose::IncludeHydration}.
     *
     * @return \Closure(): QueryBuilder
     */
    private function includeLoader(string $relatedType, ?JsonApiRequestInterface $request, QueryPurpose $purpose): \Closure
    {
        return $this->relatedExtensions($relatedType, $request)->loader($this->entityClassFor($relatedType), $purpose, self::ROOT_ALIAS);
    }

    /**
     * Groups the batch's rows by parent wire id, in query order. Every parent of the page
     * gets an entry, empty when it has no members.
     *
     * @param list<array<int|string, mixed>> $rows
     * @param list<object>                   $parents
     *
     * @return array<string, list<array<int|string, mixed>>>
     */
    private function pivotRowsByParent(array $rows, string $parentType, array $parents, RelationInterface $relation, string $relatedType): array
    {
        $pivotParents = $this->pivotParents($this->pivotAssociation($relation, $parents[0], $this->entityClassFor($relatedType)), $parents);
        $wireIds = $pivotParents->wireIds($parentType);

        $grouped = \array_fill_keys(\array_values($wireIds), []);
        foreach ($rows as $row) {
            $position = $pivotParents->positionOf($row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null);
            $wireId = $position === null ? null : $wireIds[$position] ?? null;
            if ($wireId !== null) {
                $grouped[$wireId][] = $row;
            }
        }

        return $grouped;
    }




    /**
     * The EXISTING pivot meta for the parent's pivot relation — the validation
     * read-seam. It reuses the same association-entity projection the
     * relationship-linkage endpoint reads ({@see fetchRelatedPivotMap()}): one DQL
     * statement over the association entity, each row's writable/readOnly pivot column
     * cast to its wire value, keyed by the related (far) member's id. The validator
     * folds an existing member's row under the incoming linkage meta so a partial
     * pivot update on an existing member validates in the update (preserved-value)
     * context while a genuinely-new member validates in create context.
     *
     * Returns `[]` when the relation is not a pivot-backed `belongsToMany` this
     * provider can resolve over an association entity — there is then no stored pivot,
     * so every incoming member validates as new (create context).
     *
     * @return array<string, array<string, mixed>> `relatedId => [pivotField => wire value]`
     */
    public function fetchRelationshipPivot(string $type, object $parent, RelationInterface $relation): array
    {
        $relatedType = $relation->relatedTypes()[0] ?? null;
        if ($relatedType === null || !$this->supportsPivot($relatedType, $relation)) {
            return [];
        }

        return $this->fetchRelatedPivotMap($type, $relatedType, $parent, $relation);
    }

    /**
     * The base pivot query: the far entity rooted at {@see ROOT_ALIAS}, the
     * association entity inner-joined as `pivot` (correlated on its far-side
     * `ManyToOne`, scoped to the parent on its parent-side `ManyToOne`), and each
     * declared pivot field selected as a `pivot_<field>` scalar alias so the values
     * ride each hydrated row.
     *
     * The query keeps one association row per far member, the one with the least id
     * ({@see onePivotRowPerMember()}), so it returns exactly ONE row per distinct far
     * member. This keeps pagination correct and the pivot map sound under **duplicate
     * membership** — the same far entity joined to the parent by more than one
     * association-entity row (a track added to a playlist at two positions). Without it
     * the inner join fans that member out one row per pivot row, so a windowed
     * `LIMIT`/`OFFSET` would split a member across pages and the pivot map (keyed by
     * member id) would last-row-win. Picking a row rather than grouping keeps every pivot
     * column a plain column of that row, which strict engines accept in the select list,
     * the `ORDER BY` and a keyset. The pivot relation therefore renders **one** membership's values per
     * member: where a member appears more than once the rendered pivot meta reflects
     * a representative row (the contract — pivot meta is a single per-member value
     * set, not a list).
     */
    private function pivotQuery(string $relatedType, object $parent, RelationInterface $relation): QueryBuilder
    {
        $relatedClass = $this->entityClassFor($relatedType);
        $association = $this->pivotAssociation($relation, $parent, $relatedClass);
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $idField = $relatedMetadata->getSingleIdentifierFieldName();

        $builder = $this->entityManager
            ->getRepository($relatedClass)
            ->createQueryBuilder(self::ROOT_ALIAS)
            ->innerJoin(
                $association->entityClass,
                'pivot',
                'WITH',
                DoctrineIdentifiers::joins('pivot.' . $association->farProperty, $relatedMetadata, self::ROOT_ALIAS),
            );
        $pivotParent = $this->pivotParents($association, [$parent], single: true);
        $pivotParent->scope($builder, 'pivot');
        IdsFirstQuery::ownJoin($builder, 'pivot');
        // One row per distinct far member — see the docblock (duplicate membership).
        if (!$this->onePivotRowPerMember($builder, $association, $pivotParent)) {
            $builder->groupBy(\sprintf('%s.%s', self::ROOT_ALIAS, $idField));
        }

        foreach (PivotFields::storedFor($relation) as $field) {
            // A hidden pivot field (core hidden()) is never rendered in the pivot
            // meta, so it is not selected here — it can still be filtered/sorted,
            // which reads its column on the `pivot` alias directly, not this scalar.
            if ($field->isHidden()) {
                continue;
            }
            // Select the backing column under a `pivot_<name>` alias keyed by the
            // wire name (column defaults to the name, but may differ via storedAs()).
            $builder->addSelect(\sprintf('pivot.%s AS pivot_%s', $field->column() ?? $field->name(), $field->name()));
        }

        return $builder;
    }

    /**
     * Keeps one association row per parent and far member on a pivot query, `pivot` its
     * association alias: the row with the least id among those of the same parent and far
     * member. Every pivot
     * column then reads that one row, so a strict engine needs no aggregate and a filter,
     * sort or keyset on a pivot column reads the row the page renders. An association
     * keyed by its parent and far member holds one row per pair already. False when the
     * association has no single id to pick the row by, so the caller groups instead. An
     * inverse relation's rows keyed by several fields are picked by those fields in turn.
     */
    private function onePivotRowPerMember(QueryBuilder $builder, PivotAssociation $association, PivotParents $parents): bool
    {
        $metadata = $this->entityManager->getClassMetadata($association->entityClass);
        $fields = $metadata->getIdentifierFieldNames();
        $pair = [$association->parentProperty, $association->farProperty];
        if ($association->inverse === null && \count($fields) === 2 && \array_diff($fields, $pair) === []) {
            return true;
        }
        if ($association->inverse === null && $metadata->isIdentifierComposite) {
            return false;
        }

        // The owner is the same on both rows, so only the other fields can tell them apart.
        $lower = '';
        foreach (\array_reverse(\array_values($metadata->isIdentifierComposite ? \array_diff($fields, [$association->farProperty]) : $fields)) as $field) {
            $own = DoctrineIdentifiers::fieldPath($metadata, self::PIVOT_REPRESENTATIVE_ALIAS, $field);
            $other = DoctrineIdentifiers::fieldPath($metadata, 'pivot', $field);
            $lower = $lower === '' ? \sprintf('%s < %s', $own, $other) : \sprintf('(%1$s < %2$s OR (%1$s = %2$s AND %3$s))', $own, $other, $lower);
        }

        $builder->andWhere(\sprintf(
            'NOT EXISTS (SELECT 1 FROM %1$s %2$s WHERE %3$s AND IDENTITY(%2$s.%4$s) = IDENTITY(pivot.%4$s) AND %5$s)',
            $association->entityClass,
            self::PIVOT_REPRESENTATIVE_ALIAS,
            $parents->sameParent(self::PIVOT_REPRESENTATIVE_ALIAS, 'pivot'),
            $association->farProperty,
            $lower,
        ));

        return true;
    }

    /**
     * Runs the pivot query as an ids query, loads the far entities through `$load`, and
     * returns the "mixed" rows — each a `[0 => farEntity, 'pivot_<field>' => value, …]`
     * map (the far entity at index 0, the scalar pivot fields under their
     * `pivot_<field>` aliases).
     *
     * @param \Closure(): QueryBuilder $load
     *
     * @return list<array<int|string, mixed>>
     */
    private function pivotRows(QueryBuilder $builder, \Closure $load): array
    {
        return $this->idsFirst->rows($builder, $load);
    }

    /**
     * Builds the {@see PivotCollectionResult} from the query rows: the far entities
     * (row index 0) are the items, and the pivot map is `wireId => [field => typed
     * value]` read from each row's `pivot_<field>` scalar aliases and cast per the
     * relation's declared field types.
     *
     * A member an extension's join repeats is kept once, with the values of the row it
     * first falls on, and a row whose member didn't load is left out.
     *
     * @param list<array<int|string, mixed>> $rows
     *
     * @return PivotCollectionResult<object>
     */
    private function pivotResult(
        array $rows,
        string $relatedType,
        RelationInterface $relation,
        ?int $total,
        bool $windowed = false,
        bool $hasMore = false,
    ): PivotCollectionResult {
        $encoder = $this->idEncoders->encoderFor($relatedType);
        $relatedMetadata = $this->entityManager->getClassMetadata($this->entityClassFor($relatedType));

        $items = [];
        $pivotMap = [];
        foreach ($rows as $row) {
            $far = $row[0] ?? null;
            if (!\is_object($far) || isset($items[\spl_object_id($far)])) {
                continue;
            }
            $items[\spl_object_id($far)] = $far;

            $wireId = $this->keys->wireIdOf($relatedType, $relatedMetadata, $far);
            if ($wireId === null) {
                continue;
            }

            $pivotMap[$wireId] = $this->pivotValues($row, $relation);
        }

        return new PivotCollectionResult(\array_values($items), $pivotMap, $total, $windowed, $hasMore);
    }

    /**
     * The rendered pivot values a row carries, each cast through its field's own type.
     *
     * @param array<int|string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function pivotValues(array $row, RelationInterface $relation): array
    {
        $values = [];
        foreach (PivotFields::byName($relation) as $name => $field) {
            // A hidden pivot field is filterable/sortable but never rendered in
            // the relationship meta (core hidden()); it was not selected.
            if ($field->isHidden()) {
                continue;
            }
            // The scalar was selected under the `pivot_<name>` alias (keyed by
            // wire name) in pivotQuery(); cast it through the field's own type.
            $values[$name] = PivotFields::cast($row['pivot_' . $name] ?? null, $field, $this->outputTimezone?->timezone());
        }

        return $values;
    }

    /**
     * Resolves the relation's association entity, asserting the resolver is wired
     * (it always is under Doctrine — `supportsPivot()` already gated on it).
     *
     * @param class-string $relatedClass
     */
    private function pivotAssociation(RelationInterface $relation, object $parent, string $relatedClass): PivotAssociation
    {
        \assert($this->pivotAssociations !== null);

        return $this->pivotAssociations->resolve($relation, $parent, $relatedClass);
    }

    /**
     * How the association's rows name `$parents`. With `$single` one parent is read alone.
     *
     * @param list<object> $parents
     */
    private function pivotParents(PivotAssociation $association, array $parents, bool $single = false): PivotParents
    {
        return PivotParents::of($this->entityManager, $this->ids, $this->keys, $this->idEncoders, $association, $parents, $single);
    }

    /**
     * The total of the filtered collection: the same builder re-selected as a
     * `COUNT` of the root entity, with ordering dropped (it cannot change the
     * count) and no window applied.
     *
     * With `$distinct` set the count is the **pivot** variant: a
     * `COUNT(DISTINCT …)` of the far-entity root with both ordering AND grouping
     * dropped, so the total counts distinct far members rather than joined pivot
     * rows. The page keeps one row per member ({@see onePivotRowPerMember()}), so the
     * total must match it under duplicate membership (a member joined by more than one
     * association-entity row). The scalar pivot selects and any `GROUP BY` the pivot
     * query falls back to are cleared too — a `COUNT` query carries a single ungrouped
     * select.
     */
    private function count(QueryBuilder $builder, bool $distinct = false): int
    {
        $counter = clone $builder;
        $counter->resetDQLPart('orderBy');

        if ($distinct) {
            $counter->resetDQLPart('groupBy');
        }
        // Distinct even off the pivot path: an extension may join a to-many, and the
        // hydrated rows are one per resource, so the total has to be too.
        $metadata = $this->entityManager->getClassMetadata($counter->getRootEntities()[0] ?? throw new \LogicException('The count query has no root entity.'));
        $counter->select(\sprintf('COUNT(DISTINCT %s)', DoctrineIdentifiers::entity($metadata, self::ROOT_ALIAS)));
        BoundParameters::keepUsed($counter);

        $total = $counter->getQuery()->getSingleScalarResult();

        return \is_numeric($total) ? (int) $total : 0;
    }

    /**
     * @return class-string
     */
    private function entityClassFor(string $type): string
    {
        return $this->entityClassByType[$type]
            ?? throw new \LogicException(\sprintf('No Doctrine entity class is mapped for JSON:API type "%s".', $type));
    }

    /**
     * One `WHERE id IN (…)` probe with the type's extensions applied, the same probe a
     * scoped to-one uses.
     */
    public function admitRows(string $type, array $rows, JsonApiRequestInterface $request): array
    {
        if ($rows === []) {
            return [];
        }

        $class = $this->entityClassFor($type);
        $metadata = $this->entityManager->getClassMetadata($class);

        $ids = [];
        foreach ($rows as $row) {
            $key = $this->ids->key($metadata, $this->ids->valueOf($metadata, $row));
            if ($key !== null) {
                $ids[$key] = $key;
            }
        }

        $criteria = new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []));
        $admitted = $this->matchingToOneTargetIds($class, $type, $criteria, \array_values($ids), $request);

        return \array_values(\array_filter($rows, function (object $row) use ($metadata, $admitted): bool {
            $key = $this->ids->key($metadata, $this->ids->valueOf($metadata, $row));

            return $key !== null && isset($admitted[$key]);
        }));
    }

    /**
     * One query per entity class for the proxies this entity manager holds uninitialised:
     * `WHERE id IN (…)` for a single id, and one OR'd condition per row for a composite
     * one. Hydrating a row initialises the proxy the identity map holds for it, so each
     * row keeps its object, and a proxy still uninitialised afterwards has no row. The
     * load applies no query extension: a scoped type's rows arrive here already admitted.
     */
    public function loadRows(array $rows): array
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();

        /** @var array<class-string, array{metadata: ClassMetadata<object>, rows: array<int, object>}> $pending */
        $pending = [];
        foreach ($rows as $row) {
            if (!$unitOfWork->isInIdentityMap($row) || !$unitOfWork->isUninitializedObject($row)) {
                continue;
            }

            $metadata = $this->entityManager->getClassMetadata($row::class);
            $pending[$metadata->name] ??= ['metadata' => $metadata, 'rows' => []];
            $pending[$metadata->name]['rows'][\spl_object_id($row)] = $row;
        }

        $queried = [];
        foreach ($pending as $class => ['metadata' => $metadata, 'rows' => $held]) {
            $builder = $this->entityManager->createQueryBuilder()
                ->select(self::ROOT_ALIAS)
                ->from($class, self::ROOT_ALIAS);
            if ($this->whereRowsAre($builder, $metadata, \array_values($held))) {
                $builder->getQuery()->getResult();
                $queried += $held;
            }
        }

        return \array_values(\array_filter(
            $rows,
            static fn(object $row): bool => !isset($queried[\spl_object_id($row)]) || !$unitOfWork->isUninitializedObject($row),
        ));
    }

    /**
     * One fetch-joined query per association for the uninitialised collections this
     * entity manager holds: the owners are selected again with the association joined,
     * and hydration fills each owner's collection in place, empty ones included.
     */
    public function loadCollections(array $collections): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();

        /** @var array<string, array{metadata: ClassMetadata<object>, field: string, owners: array<int, object>}> $pending */
        $pending = [];
        foreach ($collections as $collection) {
            if (!$collection instanceof PersistentCollection || $collection->isInitialized()) {
                continue;
            }

            $owner = $collection->getOwner();
            if ($owner === null || !$unitOfWork->isInIdentityMap($owner)) {
                continue;
            }

            // The association whose property holds this very collection: hydration fills
            // the owner's own, so a copy elsewhere would stay unloaded. The mapping is an
            // array on ORM 2 and an object on ORM 3, so the field is found by its value.
            $metadata = $this->entityManager->getClassMetadata($owner::class);
            $field = null;
            foreach ($metadata->getAssociationNames() as $association) {
                $property = $metadata->isCollectionValuedAssociation($association) ? $metadata->getReflectionProperty($association) : null;
                if ($property !== null && $property->isInitialized($owner) && $property->getValue($owner) === $collection) {
                    $field = $association;

                    break;
                }
            }
            if ($field === null) {
                continue;
            }

            $key = $metadata->name . "\0" . $field;
            $pending[$key] ??= ['metadata' => $metadata, 'field' => $field, 'owners' => []];
            $pending[$key]['owners'][\spl_object_id($owner)] = $owner;
        }

        foreach ($pending as ['metadata' => $metadata, 'field' => $field, 'owners' => $owners]) {
            $builder = $this->entityManager->createQueryBuilder()
                ->select(self::ROOT_ALIAS, 'jsonapi_member')
                ->from($metadata->name, self::ROOT_ALIAS)
                ->leftJoin(self::ROOT_ALIAS . '.' . $field, 'jsonapi_member');
            if ($this->whereRowsAre($builder, $metadata, \array_values($owners))) {
                $builder->getQuery()->getResult();
            }
        }
    }

    public function identifies(string $type, string $property): bool
    {
        $class = $this->entityClassByType[$type] ?? null;
        if ($class === null) {
            return true;
        }

        return \in_array($property, $this->entityManager->getClassMetadata($class)->getIdentifierFieldNames(), true);
    }

    /**
     * Narrows `$builder`'s root to `$rows`: `IN (…)` over a single id, and one AND'd
     * condition per row, OR'd together, over a composite one. False when no row has an
     * id to match.
     *
     * @param ClassMetadata<object> $metadata
     * @param list<object>          $rows
     */
    private function whereRowsAre(QueryBuilder $builder, ClassMetadata $metadata, array $rows): bool
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $ids = [];
        foreach ($rows as $row) {
            if ($metadata->isIdentifierComposite) {
                $id = $unitOfWork->getEntityIdentifier($row);
                if ($id !== []) {
                    $ids[] = $id;
                }

                continue;
            }

            $value = $this->ids->valueOf($metadata, $row);
            $key = $this->ids->key($metadata, $value);
            if ($key !== null) {
                $ids[$key] = [$metadata->getSingleIdentifierFieldName() => $value];
            }
        }
        if ($ids === []) {
            return false;
        }

        $this->ids->whereIdsAre($builder, $metadata, self::ROOT_ALIAS, \array_values($ids));

        return true;
    }

    /**
     * Reads the related rows whose foreign key holds one of the parents' keys, with the
     * related type's query extensions applied. A windowed read is bounded per parent in
     * one `ROW_NUMBER` query, as a mapped to-many's first pages are, unless window
     * functions are off or a cursor page carries a boundary, when each parent's page is
     * its own bounded query. An unwindowed read is one query partitioned by foreign key.
     */
    public function fetchByForeignKey(
        string $relatedType,
        RelationInterface $relation,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $parents = $this->primaryKeyed($parents, $foreignKey);
        if ($parents->isEmpty()) {
            return new RelatedBatch([]);
        }

        $relatedClass = $this->entityClassFor($relatedType);
        $scope = ForeignKeyScope::of($this->entityManager, $this->ids, $this->entityManager->getClassMetadata($relatedClass), $foreignKey, $parents);
        $window = $criteria->window;

        if ($window instanceof CursorWindow) {
            if ($this->windowFunctions && $scope->partitionsByColumn() && $window->after === null && $window->before === null) {
                $batch = $this->windowedBatch->fetchCursor($parents->type, \array_values($parents->parents), $relatedType, $relatedClass, $relation, $criteria, $window, $this->relatedExtensions($relatedType, $request), $scope);
                if ($batch !== null) {
                    return $batch;
                }
            }

            return $this->foreignKeyPages($relatedType, $relatedClass, $scope, $criteria, $request);
        }

        if ($window instanceof OffsetWindow) {
            if ($this->windowFunctions && $scope->partitionsByColumn()) {
                $batch = $this->windowedBatch->fetch($parents->type, \array_values($parents->parents), $relatedType, $relatedClass, $relation, $criteria, $this->relatedExtensions($relatedType, $request), $scope);
                if ($batch !== null) {
                    return $batch;
                }
            }

            return $this->foreignKeyPages($relatedType, $relatedClass, $scope, $criteria, $request);
        }

        $builder = $scope->scope($this->entityManager->getRepository($relatedClass)->createQueryBuilder('related'), 'related', select: true);
        $builder = $this->relatedExtensions($relatedType, $request)->scope($builder, 'related');
        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler, 'related');

        // A member an extension's join repeats is kept once per parent.
        $partitions = IdsFirstQuery::firstOccurrencesBy(
            $this->idsFirst->rows($builder, $this->includeLoader($relatedType, $request, QueryPurpose::FetchRelatedCollection)),
            static fn(array $row): ?string => $scope->wireIdOf($row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null),
        );

        $results = [];
        foreach ($partitions as $wireId => $members) {
            $results[$wireId] = $this->windowExecutor->run(
                null,
                countable: $criteria->wantsCount,
                all: static fn(): array => $members,
                count: static fn(): int => \count($members),
                page: static fn(int $offset, int $limit): array => \array_slice($members, $offset, $limit),
                probe: static fn(int $offset, int $limit): array => \array_slice($members, $offset, $limit),
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * Counts each parent's related rows whose foreign key holds its key, over
     * `$criteria`'s filters and the related type's query extensions, in one grouped
     * query. A parent with no rows counts `0`.
     */
    public function countByForeignKey(
        string $relatedType,
        RelationInterface $relation,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        $counts = \array_fill_keys(\array_map('strval', \array_keys($parents->keys)), 0);
        $parents = $this->primaryKeyed($parents, $foreignKey);
        if ($parents->isEmpty()) {
            return $counts;
        }

        $relatedClass = $this->entityClassFor($relatedType);
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $scope = ForeignKeyScope::of($this->entityManager, $this->ids, $relatedMetadata, $foreignKey, $parents);

        $builder = $scope->scope($this->entityManager->getRepository($relatedClass)->createQueryBuilder('related'), 'related');
        $builder = $this->relatedExtensions($relatedType, $request)->scope($builder, 'related');
        $builder = $this->applier->apply($this->filtersOnly($criteria), $builder, $this->filterHandler, $this->sortHandler, 'related');
        $builder
            ->select(\sprintf('%s AS %s', $scope->discriminator('related'), BatchScope::PARENT_DISCRIMINATOR_ALIAS))
            ->addSelect(\sprintf('COUNT(DISTINCT %s) AS jsonapi_count', DoctrineIdentifiers::path($relatedMetadata, 'related')))
            ->groupBy(BatchScope::PARENT_DISCRIMINATOR_ALIAS);

        /** @var list<array<string, mixed>> $rows */
        $rows = $builder->getQuery()->getResult();
        foreach ($rows as $row) {
            $wireId = $scope->wireIdOf($row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null);
            $count = $row['jsonapi_count'] ?? 0;
            // A parent whose key is stored in several forms counts each form's group.
            if ($wireId !== null) {
                $counts[$wireId] = ($counts[$wireId] ?? 0) + (\is_numeric($count) ? (int) $count : 0);
            }
        }

        return $counts;
    }

    /**
     * Each parent's page read on its own: one bounded query per parent, scoped by the
     * foreign key, for a cursor page with a boundary or with window functions off.
     *
     * @param class-string $relatedClass
     */
    private function foreignKeyPages(string $relatedType, string $relatedClass, ForeignKeyScope $scope, CollectionCriteria $criteria, JsonApiRequestInterface $request): RelatedBatch
    {
        $results = [];
        foreach (\array_keys($scope->parents()->keys) as $wireId) {
            $builder = $scope->only((string) $wireId)->scope(
                $this->entityManager->getRepository($relatedClass)->createQueryBuilder(self::ROOT_ALIAS),
                self::ROOT_ALIAS,
            );
            [$builder, $load] = $this->listRead($relatedType, QueryPurpose::FetchRelatedCollection, $request, builder: $builder);

            $results[(string) $wireId] = $this->relatedPage($relatedClass, $builder, $criteria, $load);
        }

        return new RelatedBatch($results);
    }

    /**
     * A single parent's related page read through the relation's foreign key, for a
     * caller that names no parent type. The parent must then be an entity, whose own id
     * is the key; {@see \haddowg\JsonApiBundle\DataProvider\RelatedReadRouter} reads
     * any other parent through {@see fetchByForeignKey()}.
     *
     * @return CollectionResult<object>
     */
    private function fetchRelatedByForeignKey(string $relatedType, object $parent, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): CollectionResult
    {
        $foreignKey = $this->foreignKeyOf($relation);
        if ($foreignKey === null) {
            throw new \LogicException(\sprintf('Relation "%s" reads through the foreign key "%s", which is no stored field or to-one relation of type "%s".', $relation->name(), (string) ForeignKey::nameOf($relation), $relatedType));
        }
        if (!$this->isEntity($parent)) {
            throw new \LogicException(\sprintf(
                'Relation "%s" reads through a foreign key, and its %s parent is not an entity, so its key is read through its type\'s serializer. Read it through the RelatedReadRouter, or call fetchByForeignKey().',
                $relation->name(),
                $parent::class,
            ));
        }

        $metadata = $this->entityManager->getClassMetadata($parent::class);
        $parentType = $this->foreignKeyParentType($parent, $relation, $foreignKey);
        // The key the parent's Id reads, as parents from elsewhere arrive keyed.
        $alternate = $this->keys->field($parentType);
        $key = $alternate !== null ? $metadata->getFieldValue($parent, $alternate) : $this->ids->valueOf($metadata, $parent);
        $parents = new ForeignKeyParents($parentType, ['0' => $parent], ['0' => $key], $this->idEncoders->encoderFor($parentType));

        return $this->fetchByForeignKey($relatedType, $relation, $foreignKey, $parents, $criteria, $request)->for('0');
    }

    /**
     * The resource type of a lone `$parent` a relation reads through `$foreignKey` for:
     * for a polymorphic foreign key, the declared type whose resource declares `$relation`,
     * else the one whose entity `$parent` is, since its type field names the parent by
     * type. Any other foreign key needs no type, and gets the parent's class.
     */
    private function foreignKeyParentType(object $parent, RelationInterface $relation, ForeignKey $foreignKey): string
    {
        $morph = $foreignKey->morphColumns();
        if ($morph === null) {
            return $parent::class;
        }

        foreach ($morph->types as $type) {
            if ($this->idEncoders->resourceFor($type)?->relationNamed($relation->name()) === $relation) {
                return $type;
            }
        }
        foreach ($morph->types as $type) {
            $class = $this->entityClassByType[$type] ?? null;
            if ($class !== null && $parent instanceof $class) {
                return $type;
            }
        }

        return $parent::class;
    }

    /**
     * `$relation`'s foreign key resolved against its related type's resource, or `null`
     * when it declares none.
     */
    private function foreignKeyOf(RelationInterface $relation): ?ForeignKey
    {
        $name = ForeignKey::nameOf($relation);
        $relatedType = $relation->relatedTypes()[0] ?? null;
        if ($name === null || $relatedType === null) {
            return null;
        }

        $resource = $this->idEncoders->resourceFor($relatedType);

        return $resource === null ? null : ForeignKey::in($name, $resource);
    }

    /**
     * The parents keyed by wire id with their stored keys, read through the resource
     * serving `$parentType`, or `null` when no resource serves it.
     *
     * @param list<object> $parents
     */
    private function foreignKeyParents(string $parentType, array $parents): ?ForeignKeyParents
    {
        $resource = $this->idEncoders->resourceFor($parentType);
        if ($resource === null) {
            return null;
        }

        $objects = [];
        $keys = [];
        foreach ($parents as $parent) {
            $wireId = $resource->getId($parent);
            $objects[$wireId] = $parent;
            $keys[$wireId] = ForeignKey::parentKey($resource, $parent);
        }

        return new ForeignKeyParents($parentType, $objects, $keys, $this->idEncoders->encoderFor($parentType));
    }

    /**
     * `$parents` keyed by their primary keys when their type's `Id` reads an alternate
     * key: a foreign key holds the primary key, while the parents arrive keyed by the value
     * their `Id` reads, so each is compared in that form alone. A `MorphTo` declaring
     * `storesAlternateKeys()` holds the alternate key, so its parents keep it. Parents that
     * aren't entities keep their keys.
     */
    private function primaryKeyed(ForeignKeyParents $parents, ForeignKey $foreignKey): ForeignKeyParents
    {
        if ($this->keys->field($parents->type) === null || ($foreignKey->toOne instanceof MorphTo && $foreignKey->toOne->storesAlternateKeys())) {
            return $parents;
        }

        $keys = $parents->keys;
        foreach ($parents->parents as $wireId => $parent) {
            if (\is_object($parent) && $this->isEntity($parent)) {
                $keys[$wireId] = $this->ids->valueOf($this->entityManager->getClassMetadata($parent::class), $parent);
            }
        }

        return new ForeignKeyParents($parents->type, $parents->parents, $keys, keysOnly: true);
    }

    /**
     * Whether Doctrine maps `$object`'s class, read without loading metadata for a class
     * it doesn't map.
     */
    private function isEntity(object $object): bool
    {
        $class = $object instanceof \Doctrine\Persistence\Proxy ? \get_parent_class($object) : $object::class;

        return \is_string($class) && !$this->entityManager->getMetadataFactory()->isTransient($class);
    }

    /**
     * The refusal of a related read whose parent is no entity and whose relation names no
     * foreign key, so nothing scopes the related rows to it.
     */
    private function unmappedParent(object $parent, RelationInterface $relation): \LogicException
    {
        return new \LogicException(\sprintf(
            'The %s cannot read relationship "%s" for its %s parent: the parent is not a Doctrine entity, so it has no association to scope the related rows by. Name the related type\'s field or to-one relation holding the parent\'s id as the foreign key argument, HasMany::make(\'%s\', \'%s\', \'<foreign key>\'), or compute the members with extractUsing().',
            self::class,
            $relation->name(),
            $parent::class,
            $relation->name(),
            $relation->relatedTypes()[0] ?? '',
        ));
    }

    /**
     * A related query is scoped by the parent's mapping, so only parents of a type an
     * entity maps.
     */
    public function scopesToParentsOf(string $parentType): bool
    {
        return isset($this->entityClassByType[$parentType]);
    }

    /**
     * A relation is scoped when a query extension applies to any of its related types:
     * its include and linkage then load through the extended query.
     */
    public function scopesRelatedReads(RelationInterface $relation): bool
    {
        foreach ($relation->relatedTypes() as $relatedType) {
            if ($this->extensionsFor($relatedType) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The extensions whose {@see DoctrineExtensionInterface::supports()} is
     * true for `$type`, preserving the injected (priority) order.
     *
     * @return list<DoctrineExtensionInterface>
     */
    private function extensionsFor(string $type): array
    {
        return \array_values(\array_filter(
            $this->extensions,
            static fn(DoctrineExtensionInterface $extension): bool => $extension->supports($type),
        ));
    }

    /**
     * The extensions for `$type`, recorded as applied to the current request's queries.
     *
     * @return list<DoctrineExtensionInterface>
     */
    private function appliedExtensionsFor(string $type): array
    {
        $extensions = $this->extensionsFor($type);
        $this->appliedExtensions?->record($extensions);

        return $extensions;
    }

    /**
     * Applies the extensions for the context's type to `$builder`. A builder an extension
     * returns in its place keeps the statement's aliases.
     */
    private function extend(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        foreach ($this->appliedExtensionsFor($context->type) as $extension) {
            $applied = $extension->apply($builder, $context);
            if ($applied !== $builder) {
                ExtensionAliases::share($builder, $applied);
            }
            $builder = $applied;
        }

        return $builder;
    }

    /**
     * The refusal of a polymorphic to-many, whose members span entity classes, so no
     * single query reads them.
     */
    private function polymorphicToManyRefused(RelationInterface $relation, string $read, string $query): \LogicException
    {
        return new \LogicException(\sprintf(
            'The %s does not support %s for the polymorphic (morph-to-many) relationship "%s": its members span entity classes and cannot be %s. Declare the relation with identifiedBy() so each type\'s members load by id, compute it with extractUsing(), or supply a custom DataProvider that resolves the members across types.',
            self::class,
            $read,
            $relation->name(),
            $query,
        ));
    }
}
