<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\Keyset\CursorTokenMinter;
use haddowg\JsonApi\Collection\Keyset\InMemoryKeyset;
use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Collection\Keyset\KeysetResolver;
use haddowg\JsonApi\Collection\LinkRows\InMemoryLinkRows;
use haddowg\JsonApi\Collection\LinkRows\LinkRowKeysInterface;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQueryInterface;
use haddowg\JsonApi\Collection\WindowExecutor;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoresIdentifiersInterface;
use haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterArmInterface;
use haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterHandler;
use haddowg\JsonApi\Resource\Sort\InMemory\ArraySortArmInterface;
use haddowg\JsonApi\Resource\Sort\InMemory\ArraySortHandler;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiBundle\Action\ActionDescriptor;

/**
 * An in-memory read provider: a test double and conformance witness. It reads
 * from a per-type {@see InMemoryStore} of domain objects keyed by id and answers
 * `fetchOne()` / `fetchCollection()` straight from it, so a slice runs with zero
 * database.
 *
 * Collections run the same {@see CriteriaApplier} matching as the Doctrine
 * provider, executed through core's reference in-memory handlers
 * ({@see ArrayFilterHandler} / {@see ArraySortHandler}) with an `array_slice`
 * for the pagination window — so a spec test failing on one provider but not
 * the other localizes the bug to that provider's *execution*.
 *
 * It lives in `src/` (not `tests/`) so it is reusable as a documented worked
 * example, mirroring how core ships its `InMemory\Array{Filter,Sort}Handler`.
 * One instance answers for a single `$type`. To make a slice writable, pass an
 * identifier closure and hand {@see store()} to an
 * {@see \haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister}; the two then
 * share one store, so writes are immediately readable.
 *
 * `TModel` is the class of the stored rows, inferred from `$items` or the closures, so
 * a closure typed on that class is accepted.
 *
 * @template-covariant TModel of object = object
 *
 * @implements DataProviderInterface<object>
 * @implements PivotAwareProviderInterface<object>
 */
final class InMemoryDataProvider implements DataProviderInterface, PivotAwareProviderInterface, ScopesRelatedReadsInterface, FetchesByIdsInterface, AdmitsIdsInterface, QueriesFilteredCollectionInterface, LinkRowQueryInterface, LinkRowKeysInterface, ReadsByForeignKeyInterface
{
    /**
     * @var InMemoryStore<TModel>
     */
    private readonly InMemoryStore $store;

    private readonly CriteriaApplier $applier;

    private readonly WindowExecutor $windowExecutor;

    private readonly ScopedArrayFilterHandler $filterHandler;

    private readonly ScopedArraySortHandler $sortHandler;

    private readonly KeysetResolver $keysetResolver;

    private readonly InMemoryKeyset $keyset;

    private readonly CursorTokenMinter $minter;

    /**
     * @param iterable<int|string, TModel>         $items    objects keyed by id
     * @param (\Closure(TModel): string)|null      $identify reads an item's id; required only if a
     *                                                       persister writes through {@see store()}
     * @param (\Closure(TModel, string): void)|null $assignId writes a minted id onto an item; pass it to
     *                                                       make the shared store assign store-provided
     *                                                       (auto-increment) ids on an id-less create
     * @param string                               $idColumn the model member the cursor (keyset) page reads as the
     *                                                       primary-key tiebreaker (via core's `Accessor`); defaults to `id`
     * @param iterable<ArrayFilterArmInterface>    $filterArms author arms for custom `FilterInterface` types (this provider is
     *                                                         hand-constructed, so arms are passed here rather than DI-tagged)
     * @param iterable<ArraySortArmInterface>      $sortArms   author arms for custom `SortInterface` types
     * @param ?InMemorySnapshotCoordinator         $coordinator coordinates a cross-store single-pass snapshot for atomic
     *                                                          rollback; pass the SAME instance to every related store so
     *                                                          a rollback preserves cross-store object identity
     */
    public function __construct(
        private readonly string $type,
        iterable $items,
        ?\Closure $identify = null,
        ?\Closure $assignId = null,
        private readonly string $idColumn = 'id',
        iterable $filterArms = [],
        iterable $sortArms = [],
        ?InMemorySnapshotCoordinator $coordinator = null,
    ) {
        $this->store = new InMemoryStore($items, $identify, $assignId, $coordinator);
        $this->applier = new CriteriaApplier();
        $this->windowExecutor = new WindowExecutor();
        $this->filterHandler = new ScopedArrayFilterHandler(new ArrayFilterHandler($filterArms));
        $this->sortHandler = new ScopedArraySortHandler(new ArraySortHandler($sortArms));
        $this->keysetResolver = new KeysetResolver();
        $this->keyset = new InMemoryKeyset();
        $this->minter = new CursorTokenMinter(new CursorCodec());
    }

    /**
     * The backing store, shared with an {@see \haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister}
     * to make this type writable.
     *
     * @return InMemoryStore<TModel>
     */
    public function store(): InMemoryStore
    {
        return $this->store;
    }

    /**
     * The in-memory store reads every relation off the parent, so its related reads
     * never scope beyond the parent's own value.
     */
    public function scopesRelatedReads(RelationInterface $relation): bool
    {
        return false;
    }

    public function supports(string $type): bool
    {
        return $type === $this->type;
    }

    /**
     * An identified `MorphToMany`'s link rows are the rows its `identifiedBy()` closure
     * returns off the stored parent, queried by core's reference {@see InMemoryLinkRows}.
     */
    public function queryLinkRows(mixed $parent, MorphToMany $relation, LinkRowQuery $query, JsonApiRequestInterface $request): CollectionResult
    {
        return (new InMemoryLinkRows())->queryLinkRows($parent, $relation, $query, $request);
    }

    /**
     * The keys of the link rows each stored parent holds, read by core's reference
     * {@see InMemoryLinkRows}.
     */
    public function linkRowKeys(array $parents, MorphToMany $relation, array $types, JsonApiRequestInterface $request): array
    {
        return (new InMemoryLinkRows())->linkRowKeys($parents, $relation, $types, $request);
    }

    public function fetchOne(string $type, string $id): ?object
    {
        return $this->store->find($id);
    }

    public function fetchByIds(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        $rows = [];
        foreach ($ids as $id) {
            $row = $this->store->find($id);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function admitIds(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        return \array_values(\array_filter($ids, fn(string $id): bool => $this->store->find($id) !== null));
    }

    /**
     * The store holds every row it serves, so nothing is hidden.
     */
    public function scopesFetchByIds(string $type): bool
    {
        return false;
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        // A cursor (keyset) window is its own execution: the keyset builds its OWN
        // NULL=largest order and the strictly-after predicate, so the plain sort
        // handler is bypassed (it omits the null-forcing + the PK tiebreak). The
        // filters still apply (and `?sort` is still validated against the
        // vocabulary by the keyset resolver); an OffsetWindow / null window stays
        // on the shared executor tail, byte-identical to before.
        if ($criteria->window instanceof CursorWindow) {
            return $this->runCursor($criteria, $this->store->all());
        }

        // Count-free by default: count the pre-window total only when the
        // handler resolved a COUNT for this fetch (the paginator's withCount() author
        // opt-in, or ?withCount=_self_ under a countable() resource); otherwise the
        // executor fetches count-free via the window+1 probe and reports `hasMore`.
        return $this->applyAndWindow($criteria, $this->store->all(), countable: $criteria->wantsCount);
    }

    /**
     * The store has no native query to hand out.
     */
    public function queryFiltered(string $type, CollectionCriteria $criteria, ActionDescriptor $action): ?object
    {
        return null;
    }

    /**
     * The filtered store, in ascending id order (numeric ids compare as numbers). The
     * rows are already in memory, so `$batch` changes nothing here.
     */
    public function eachFiltered(string $type, CollectionCriteria $criteria, ActionDescriptor $action, int $batch): iterable
    {
        /** @var list<object> $rows */
        $rows = $this->applier->applyFilters($criteria, $this->store->all(), $this->filterHandler);

        $keyed = [];
        foreach ($rows as $row) {
            $keyed[] = [(string) $this->store->idOf($row), $row];
        }
        \usort($keyed, static fn(array $a, array $b): int => \strnatcmp($a[0], $b[0]));

        foreach ($keyed as [, $row]) {
            yield $row;
        }
    }

    public function fetchRelatedCollection(
        string $relatedType,
        object $parent,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): CollectionResult {
        // Read the related objects off the parent via the relation's public
        // accessor (honours storedAs/extractUsing; the default accessor returns
        // the stored related collection), then run the same criteria pipeline as
        // a primary collection fetch. Count-free by default: the related
        // endpoint counts only when the handler resolved a COUNT for this fetch
        // (`$criteria->wantsCount` — the relation paginator's withCount() author
        // opt-in, or ?withCount=_self_ under a countable() relation); otherwise it
        // paginates count-free (no total, the page driven by a limit+1 probe).
        // A null related value (an unset association) is an empty collection; a raw id
        // where an object belongs throws rather than rendering an empty identifier.
        $items = $this->relatedMembers($parent, $relation, $relation->readValue($parent, $request));

        // A cursor (keyset) window on the related endpoint runs the SAME keyset
        // execution as the primary collection — the parent scoping is already done
        // (the items were read off the parent), so only the source array differs. A to-many's
        // members are objects; the filter narrows
        // the accessor's mixed members to the keyset's list<object> contract. The
        // OffsetWindow / null-window tail stays byte-identical.
        if ($criteria->window instanceof CursorWindow) {
            return $this->runCursor(
                $criteria,
                \array_values(\array_filter($items, static fn(mixed $item): bool => \is_object($item))),
            );
        }

        return $this->applyAndWindow($criteria, $items, $criteria->wantsCount);
    }

    /**
     * The in-memory witness for the batched related fetch: for
     * each parent it reads the related object(s) off the parent through the relation's
     * public accessor, applies `$criteria`'s filters/sorts via the shared
     * {@see CriteriaApplier}, and runs the same {@see \haddowg\JsonApi\Collection\WindowExecutor}
     * tail as {@see fetchRelatedCollection()} — keyed by the parent's wire id. This is
     * {@see fetchRelatedCollection()} lifted to a per-parent loop, so the per-parent
     * result is byte-identical to a one-at-a-time fetch; the Doctrine provider runs the
     * structurally-equivalent IN-fetch + PHP partition (Approach B). A parent the store
     * cannot identify is skipped (it has no wire id to key on); a polymorphic to-many's
     * mixed members are still a single iterable off the parent, so they window like any
     * other (the documented in-memory support, vs the Doctrine boundary).
     *
     * A **to-one** relation is the {@see \haddowg\JsonApiBundle\DataProvider\RelatedIncludeBatcher}
     * include arm: each parent's {@see RelationInterface::readValue()}
     * is the single related object (or `null`), wrapped as a 0-or-1
     * {@see CollectionResult} keyed by the parent's wire id — no window, no criteria
     * (a to-one include has neither). The orchestrator writes back `items[0] ?? null`
     * onto the to-one column, so the rendered linkage is unchanged.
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
        $results = [];
        foreach ($parents as $parent) {
            $wireId = $this->store->idOf($parent);
            if ($wireId === null) {
                continue;
            }

            // A to-one relation reads a single object (or null) off the parent — wrap
            // it as a 0-or-1 result rather than asserting it is iterable.
            if (!$relation->isToMany()) {
                $results[$wireId] = new CollectionResult($this->relatedMembers($parent, $relation, $relation->readValue($parent, $request)));

                continue;
            }

            // A WINDOWED to-many include appends a deterministic PK tiebreak to the sort
            // so ties resolve by id (not PHP-usort insertion order) — the SAME tiebreak
            // the Doctrine native ROW_NUMBER batch appends to its ORDER BY, so the two
            // providers are provably identical on ties, not
            // coincidentally identical when insertion order happens to equal PK order.
            // A plain (un-windowed) include is tiebroken the same way whenever it is
            // sorted, as every sorted read is ({@see applyAndWindow()}).
            $batchCriteria = $criteria->window instanceof OffsetWindow
                ? $this->withPkTiebreak($criteria)
                : $criteria;

            $results[$wireId] = $this->fetchRelatedCollection(
                $relation->relatedTypes()[0] ?? $parentType,
                $parent,
                $relation,
                $batchCriteria,
                $request,
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * Each parent's page of the stored rows whose foreign key holds its key: a field's
     * value compared with the parent's key as strings, or a to-one's value, the parent
     * object itself or its key. Each parent's rows then run the criteria pipeline
     * {@see fetchRelatedCollection()} runs, with the PK tiebreak a windowed batch appends.
     */
    public function fetchByForeignKey(
        string $relatedType,
        RelationInterface $relation,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $results = [];
        foreach ($this->rowsByForeignKey($foreignKey, $parents) as $wireId => $rows) {
            $results[$wireId] = $this->queryRows($rows, $criteria);
        }

        return new RelatedBatch($results);
    }

    public function countByForeignKey(
        string $relatedType,
        RelationInterface $relation,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        $counts = [];
        foreach ($this->rowsByForeignKey($foreignKey, $parents) as $wireId => $rows) {
            $counts[$wireId] = \count($this->applier->apply($criteria, $rows, $this->filterHandler, $this->sortHandler));
        }

        return $counts;
    }

    /**
     * The stored rows grouped by the parent their foreign key holds, every parent
     * present, in store order.
     *
     * @return array<string, list<object>>
     */
    private function rowsByForeignKey(ForeignKey $foreignKey, ForeignKeyParents $parents): array
    {
        $byObject = [];
        foreach ($parents->parents as $wireId => $parent) {
            $byObject[\spl_object_id($parent)] = (string) $wireId;
        }

        $grouped = \array_fill_keys(\array_map('strval', \array_keys($parents->keys)), []);
        $morph = $foreignKey->morphColumns();
        foreach ($this->store->all() as $row) {
            if ($morph !== null) {
                // The pair must name the parents' type, and its id may be in either stored form.
                $pair = $morph->pair($row);
                $wireId = $pair === null || $pair[0] !== $parents->type
                    ? null
                    : ($parents->wireIdOf($pair[1]) ?? (\array_key_exists($pair[1], $parents->keys) ? (string) $pair[1] : null));
                if ($wireId !== null) {
                    $grouped[$wireId][] = $row;
                }

                continue;
            }

            $value = Accessor::get($row, $foreignKey->column);
            $wireId = \is_object($value) && isset($byObject[\spl_object_id($value)])
                ? $byObject[\spl_object_id($value)]
                : $parents->wireIdOf($value);
            if ($wireId !== null) {
                $grouped[$wireId][] = $row;
            }
        }

        return $grouped;
    }

    /**
     * `$rows`, already-loaded rows of this type another read found, run through `$criteria`
     * as {@see fetchByForeignKey()} runs each parent's.
     *
     * @internal
     *
     * @param list<object> $rows
     *
     * @return CollectionResult<object>
     */
    public function queryRows(array $rows, CollectionCriteria $criteria): CollectionResult
    {
        return match (true) {
            $criteria->window instanceof CursorWindow => $this->runCursor($criteria, $rows),
            $criteria->window instanceof OffsetWindow => $this->applyAndWindow($this->withPkTiebreak($criteria), $rows, $criteria->wantsCount),
            default => $this->applyAndWindow($criteria, $rows, $criteria->wantsCount),
        };
    }

    /**
     * Returns `$criteria` with a final PK-tiebreak sort appended (the in-memory witness's
     * half of the windowed-batch determinism fix): a synthetic `id` sort
     * is added to the declared vocabulary AND to the resolved order (after the requested
     * sort, or after the resource default when none was requested), so the shared
     * {@see CriteriaApplier} cascades it as the least-significant key — the same final
     * `id ASC` level the Doctrine native ORDER BY appends. The tiebreak never overrides an
     * explicit sort; it only orders rows tied on every requested/default column.
     */
    private function withPkTiebreak(CollectionCriteria $criteria): CollectionCriteria
    {
        $tiebreak = new SortByField('__jsonapi_pk_tiebreak', $this->idColumn);

        $requested = $criteria->queryParameters->sort;
        // With nothing requested the tiebreak rides the default order instead, so the
        // default still applies.
        $sort = $requested === [] ? [] : [...$requested, $tiebreak->key()];

        // The default sort applies only when no sort was requested; append the tiebreak
        // to it too so a default-ordered window is tiebroken the same way.
        $defaultSort = $requested === []
            ? [...$criteria->defaultSort, new SortDirective($tiebreak, descending: false)]
            : $criteria->defaultSort;

        return new CollectionCriteria(
            new QueryParameters(
                $criteria->queryParameters->fields,
                $criteria->queryParameters->includes,
                sort: $sort,
                filter: $criteria->queryParameters->filter,
                pagination: $criteria->queryParameters->pagination,
            ),
            $criteria->filters,
            sorts: [...$criteria->sorts, $tiebreak],
            window: $criteria->window,
            defaultSort: $defaultSort,
            aliasOf: $criteria->aliasOf,
            // Preserve the count decision through the tiebreak rebuild: a
            // windowed include of a countable relation counts, so the rebuilt
            // criteria must carry the same wantsCount the batcher resolved.
            wantsCount: $criteria->wantsCount,
            request: $criteria->request,
            paths: $criteria->paths,
        );
    }

    /**
     * `$criteria` with the PK tiebreak ({@see withPkTiebreak()}) when a sort is in force,
     * a requested sort on a type that declares sorts or a default sort, and it doesn't
     * carry the tiebreak already.
     */
    private function withPkTiebreakWhenSorted(CollectionCriteria $criteria): CollectionCriteria
    {
        // A requested sort on a type declaring none keeps its "sorting unsupported" refusal.
        $sorted = $criteria->queryParameters->sort !== []
            ? $criteria->sorts !== []
            : $criteria->defaultSort !== [];
        if (!$sorted) {
            return $criteria;
        }
        foreach ($criteria->sorts as $sort) {
            if ($sort->key() === '__jsonapi_pk_tiebreak') {
                return $criteria;
            }
        }

        return $this->withPkTiebreak($criteria);
    }

    /**
     * The in-memory witness — and the definition of correct `?withCount` behaviour —
     * counts each parent's **filtered** related set: it reads the related objects off
     * every parent through the relation's public accessor, applies `$criteria`'s
     * filters via the shared {@see CriteriaApplier} (the same matching the related
     * endpoint runs), and counts the survivors, keying by the parent's wire id. With an empty
     * criteria (the common no-relatedQuery case) every
     * member survives, so the count is raw membership unchanged; a parent whose
     * filtered set is empty reports `0`. A polymorphic to-many is supported here — the
     * mixed members are still a single iterable off the parent, so they count like any
     * other (the documented in-memory support, vs the Doctrine boundary). A parent the
     * store cannot identify is skipped.
     *
     * @param list<object> $parents
     *
     * @return array<string, int>
     */
    public function countRelated(
        string $type,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        $counts = [];
        foreach ($parents as $parent) {
            $id = $this->store->idOf($parent);
            if ($id === null) {
                continue;
            }

            $items = $this->relatedMembers($parent, $relation, $relation->readValue($parent, $request));

            // Apply the relation's relatedQuery filters over the array exactly as a
            // related-collection fetch would; an empty criteria leaves the set whole.
            // No window/sort is carried (a count needs no page or order), so this only
            // ever filters.
            $filtered = $this->applier->apply($criteria, $items, $this->filterHandler, $this->sortHandler);

            $counts[$id] = \count($filtered);
        }

        return $counts;
    }

    /**
     * The in-memory witness for the single to-one match: wrap the one
     * related object in a 1-element list and run the same {@see CriteriaApplier} filter
     * pass {@see countRelated()} runs over a parent's related set (filter only — no
     * window/sort, which are irrelevant to a single member), returning whether the object
     * survived. An unknown filter key `400`s in the applier exactly as the to-many
     * endpoint.
     */
    public function relatedToOneMatches(
        string $relatedType,
        object $related,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): bool {
        return $this->matchesOne($criteria, $related);
    }

    /**
     * The BATCHED in-memory witness for a to-one match over a page of parents: read each
     * parent's single to-one target off the parent via the relation's
     * public accessor and run the same 1-element {@see CriteriaApplier} match per object,
     * keyed by the parent's wire id. A parent whose to-one is `null` is a no-match
     * (`false`); a parent the store cannot identify is skipped (it has no wire id to key
     * on). This loops in PHP exactly as {@see relatedToOneMatches()} does per object, so a
     * batched result is byte-identical to a one-at-a-time probe.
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
        $matches = [];
        foreach ($parents as $parent) {
            $wireId = $this->store->idOf($parent);
            if ($wireId === null) {
                continue;
            }

            $related = $this->relatedMembers($parent, $relation, $relation->readValue($parent, $request))[0] ?? null;
            $matches[$wireId] = $related !== null && $this->matchesOne($criteria, $related);
        }

        return $matches;
    }

    /**
     * Whether the single `$related` object survives `$criteria`'s filters — the shared
     * body of {@see relatedToOneMatches()} and {@see relatedToOneMatchesBatch()}: apply
     * the criteria (filter only, the window/sort irrelevant to one member) over a
     * 1-element list and report whether it survived.
     */
    private function matchesOne(CollectionCriteria $criteria, object $related): bool
    {
        $filtered = $this->applier->apply($criteria, [$related], $this->filterHandler, $this->sortHandler);

        return \count($filtered) === 1;
    }

    /**
     * Checks that every relation the read of `$entities` can render holds related
     * objects, so a model that stores raw ids fails loudly instead of rendering
     * identifiers with an empty `id`. A hidden relation renders nothing and is skipped.
     *
     * `$read` reads a relation's value, `readValue()` when omitted, and a relation
     * `$readable` refuses for a parent is skipped there, since it renders nothing.
     *
     * @param list<object>                                         $entities
     * @param iterable<RelationInterface>                          $relations
     * @param (\Closure(object, RelationInterface): mixed)|null    $read
     * @param (\Closure(object, RelationInterface): bool)|null     $readable
     *
     * @throws \LogicException when a relation member is not an object
     */
    public function assertRelatedObjects(array $entities, iterable $relations, JsonApiRequestInterface $request, ?\Closure $read = null, ?\Closure $readable = null): void
    {
        foreach ($relations as $relation) {
            // Its target is identified by a stored pair, not held on the model.
            if ($relation instanceof StoresIdentifiersInterface && $relation->storesIdentifiers()) {
                continue;
            }
            // Its members are found through another type's link rows.
            if ($relation instanceof BelongsToMany && $relation->isInverse()) {
                continue;
            }

            foreach ($entities as $entity) {
                if ($relation->isHiddenFor($request, $entity) || ($readable !== null && !$readable($entity, $relation))) {
                    continue;
                }
                $this->relatedMembers($entity, $relation, $read !== null ? $read($entity, $relation) : $relation->readValue($entity, $request));
            }
        }
    }

    /**
     * A relation's read value as its list of related objects: a to-one's object (or
     * none), a to-many's members (none for a null value).
     *
     * @return list<object>
     *
     * @throws \LogicException when the value or a member is not an object; the store
     *                          holds related objects, never their ids
     */
    private function relatedMembers(object $parent, RelationInterface $relation, mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (!$relation->isToMany()) {
            if (!\is_object($value)) {
                throw $this->notAnObject($relation, $value);
            }

            return [$value];
        }

        if (!\is_iterable($value)) {
            throw $this->notAnObject($relation, $value);
        }

        $members = [];
        foreach ($value as $member) {
            if (!\is_object($member)) {
                throw $this->notAnObject($relation, $member);
            }
            $members[] = $member;
        }

        return $members;
    }

    private function notAnObject(RelationInterface $relation, mixed $value): \LogicException
    {
        return new \LogicException(\sprintf(
            'The in-memory "%s" store holds a %s for its "%s" relation where it needs the related object. '
            . 'Store the related objects themselves on the model, not their ids.',
            $this->type,
            \get_debug_type($value),
            $relation->name(),
        ));
    }

    /**
     * The stored values of `$parent`'s pivot rows for `$relation`, keyed by the member's id:
     * the rows the {@see \haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister} wrote
     * into the store holding the parent, so the validator merges a member's incoming pivot
     * over the row it already has.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fetchRelationshipPivot(string $type, object $parent, RelationInterface $relation): array
    {
        return self::pivotValues($parent, $relation, keepDates: false);
    }

    /**
     * The in-memory store reads its pivot rows but doesn't query them, so no pivot field is a
     * filter or sort key here and the related reads take the plain path.
     */
    public function supportsPivot(string $relatedType, RelationInterface $relation): bool
    {
        return false;
    }

    /**
     * Never called, as {@see supportsPivot()} routes every related read to the plain path.
     */
    public function fetchRelatedPivotCollection(
        string $relatedType,
        object $parent,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): PivotCollectionResult|PivotCursorCollectionResult {
        throw new \LogicException(\sprintf('The in-memory provider of "%s" does not query pivot rows.', $relatedType));
    }

    public function fetchRelatedPivotMap(string $parentType, string $relatedType, object $parent, RelationInterface $relation): array
    {
        return self::pivotValues($parent, $relation);
    }

    /**
     * Each parent's stored pivot values for `$relation`, keyed by the parent's id in the store
     * holding it, then the member's. The rows live with the parent, so this provider answers
     * for parents held by any in-memory store.
     */
    public function fetchRelatedPivotMapBatch(string $parentType, string $relatedType, array $parents, RelationInterface $relation): array
    {
        $maps = [];
        foreach ($parents as $parent) {
            $id = InMemoryStore::holding($parent)?->idOf($parent);
            $values = self::pivotValues($parent, $relation);
            if ($id !== null && $values !== []) {
                $maps[$id] = $values;
            }
        }

        return $maps;
    }

    /**
     * `$parent`'s stored pivot rows for `$relation`, each keyed by the stored field's name and
     * cast to its wire value. A date is kept as it is stored unless `$keepDates` is false,
     * since this provider doesn't know the output zone of the server rendering it: the
     * pivot meta serializer casts it in that zone, as the Doctrine provider casts its dates.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function pivotValues(object $parent, RelationInterface $relation, bool $keepDates = true): array
    {
        $store = InMemoryStore::holding($parent);
        if ($store === null || !$relation instanceof BelongsToMany || $relation->storedPivotFields() === []) {
            return [];
        }

        $values = [];
        foreach ($store->pivotRows($parent, $relation->column() ?? $relation->name()) as $member => $row) {
            foreach ($relation->storedPivotFields() as $field) {
                $value = $row[$field->column() ?? $field->name()] ?? null;
                $values[(string) $member][$field->name()] = $keepDates && $value instanceof \DateTimeInterface ? $value : PivotFields::cast($value, $field);
            }
        }

        return $values;
    }

    /**
     * The in-memory cursor (keyset) execution — the **ground truth** the Doctrine
     * push-down matches byte-for-byte. It resolves the keyset
     * columns (the active sort + the appended/deduped PK; validates `?sort`),
     * applies the filters, checks the cursor against the resolved columns (a stale
     * cursor → 400), then runs {@see InMemoryKeyset}: sort by the forced
     * NULL=largest order, keep the rows strictly after the boundary, over-fetch
     * `limit + 1`, slice, and (for a backward page) flip the directions and
     * reverse. Tokens are minted off the sliced page via the shared
     * {@see CursorTokenMinter}.
     *
     * @param list<object> $items
     *
     * @return CursorCollectionResult<object>
     */
    private function runCursor(CollectionCriteria $criteria, array $items): CursorCollectionResult
    {
        $window = $criteria->window;
        \assert($window instanceof CursorWindow);

        // Resolve the keyset columns (the active sort + the PK) through the core
        // resolver, feeding it the criteria's sort inputs so
        // `?sort` validates against the vocabulary exactly as the plain path does.
        // The PK direction for a PK-only keyset follows the resource
        // default-sort-on-PK; with none it is ascending (the resolver's default).
        [$columns] = $this->applier->keysetColumns($criteria, $this->keysetResolver->resolve(
            $criteria->queryParameters->sort,
            $criteria->sorts,
            $criteria->defaultSort,
            $this->idColumn,
            request: $criteria->request,
        ), admitting: true);

        // Apply the FILTERS only — the keyset owns the order, so the plain sort is
        // never applied (a sort-stripped criteria leaves the filter application
        // untouched and adds no ordering).
        $items = $this->applyFiltersOnly($criteria, $items);
        // `?withCount=_self_` counts the filtered collection, before the keyset bound.
        $total = $criteria->wantsCount ? \count($items) : null;

        // page[before] wins over page[after]: a backward page flips the column
        // directions (which, under NULL=largest, flips the null bucket too) and
        // the after-predicate, so "strictly after under the reversed order" means
        // "strictly before under the natural order".
        $backward = $window->before !== null;
        $boundary = $backward ? $window->before : $window->after;
        $orderColumns = $backward ? $this->flip($columns) : $columns;

        if ($boundary !== null) {
            $parameter = $backward ? 'page[before]' : 'page[after]';
            $this->keysetResolver->assertFresh($boundary, $columns, $parameter);
        }

        $sorted = $this->keyset->sort($items, $orderColumns);
        if ($boundary !== null) {
            $sorted = $this->keyset->after($sorted, $boundary, $orderColumns);
        }

        // Over-fetch by one: the surplus proves a further page (forward → next,
        // backward → prev). Slice to the limit, then re-orient a backward page to
        // natural forward order for rendering.
        $hasSurplus = \count($sorted) > $window->limit;
        $page = \array_slice($sorted, 0, $window->limit);
        if ($backward) {
            $page = \array_reverse($page);
        }

        return $this->minter->mint(
            $window,
            $columns,
            \array_values($page),
            $hasSurplus,
            static fn(object $row, string $column): string|int|float|bool|null => CursorTokenMinter::coerce(Accessor::get($row, $column)),
            $total,
        );
    }

    /**
     * Applies the criteria's FILTERS to `$items` (never the sort — the keyset owns
     * the order). A sort-stripped, window-less criteria reuses the shared
     * {@see CriteriaApplier} so the filter semantics are identical to a plain
     * fetch; the empty sort + default sort means the applier adds no ordering.
     *
     * @param list<object> $items
     *
     * @return list<object>
     */
    private function applyFiltersOnly(CollectionCriteria $criteria, array $items): array
    {
        $filterOnly = new CollectionCriteria(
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
            request: $criteria->request,
            paths: $criteria->paths,
        );

        /** @var list<object> $applied */
        $applied = $this->applier->apply($filterOnly, $items, $this->filterHandler, $this->sortHandler);

        return $applied;
    }

    /**
     * The keyset columns with every direction flipped — the backward-page order
     * (which, under NULL=largest, also flips the null-bucket placement because the
     * comparator reads the per-column direction directly).
     *
     * @param list<KeysetColumn> $columns
     *
     * @return list<KeysetColumn>
     */
    private function flip(array $columns): array
    {
        return \array_map(
            static fn(KeysetColumn $column): KeysetColumn => $column->flipped(),
            $columns,
        );
    }

    /**
     * Applies `$criteria` (filter + sort) to `$items` through core's reference
     * in-memory handlers, then delegates the window/count/count-free tail to the
     * shared {@see WindowExecutor} over `array_slice`/`count`
     * closures — the shared tail of {@see fetchCollection()} and
     * {@see fetchRelatedCollection()}.
     *
     * When `$countable` is false (a non-countable related to-many)
     * the executor builds the window **count-free**: the result carries no total,
     * only a `hasMore` flag derived from a limit+1 probe — so the handler renders a
     * count-free page (no `total`/`last`). A primary collection and a countable
     * relation pass `$countable` true and carry the pre-window total as before. The
     * in-memory `count(items) > offset + count(page)` form is equivalent to the
     * executor's limit+1 probe.
     *
     * @param list<mixed> $items
     *
     * @return CollectionResult<object>
     */
    private function applyAndWindow(CollectionCriteria $criteria, array $items, bool $countable): CollectionResult
    {
        // A sorted read orders the rows tied on every sort column by id, as the Doctrine
        // provider's ids query does.
        $criteria = $this->withPkTiebreakWhenSorted($criteria);

        /** @var list<object> $items */
        $items = $this->applier->apply(
            $criteria,
            $items,
            $this->filterHandler,
            $this->sortHandler,
        );

        return $this->windowExecutor->run(
            $criteria->window,
            $countable,
            all: static fn(): array => $items,
            count: static fn(): int => \count($items),
            page: static fn(int $offset, int $limit): array => \array_slice($items, $offset, $limit),
            probe: static fn(int $offset, int $limit): array => \array_slice($items, $offset, $limit),
        );
    }
}
