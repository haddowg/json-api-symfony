<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\ParserResult;
use Doctrine\ORM\Query\QueryException;
use Doctrine\ORM\Query\ResultSetMapping;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\Keyset\CursorTokenMinter;
use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Collection\Keyset\KeysetResolver;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortMatcher;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\CriteriaApplier;
use haddowg\JsonApiBundle\DataProvider\RelatedBatch;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;

/**
 * The bounded ROW_NUMBER windowed-include batch (ADR 0033): ONE native SQL
 * query per relation windows a whole page of parents' related collections to ~limit
 * rows each, returning the REAL per-parent total — the fix for the 6a batch
 * ({@see DoctrineDataProvider::fetchRelatedCollectionBatch()}) materialising every
 * parent's WHOLE related set then slicing in PHP (a massive over-fetch on a large
 * relation, with a page-size total rather than the true cardinality).
 *
 * The shape is a derived-table window (portable across every targeted engine: MySQL
 * 8 / MariaDB 10.2 / SQLite 3.25 / any PostgreSQL — a CTE buys nothing here):
 *
 *     SELECT * FROM
 *       (SELECT w.*,
 *              ROW_NUMBER() OVER (PARTITION BY w.<parentAlias> ORDER BY <sort>, <pk>) AS jsonapi_rn,
 *              COUNT(*)     OVER (PARTITION BY w.<parentAlias>)                        AS jsonapi_total
 *       FROM ( <inner DQL SQL> ) w
 *     ) x
 *     WHERE x.jsonapi_rn <= ?
 *
 * **The inner query is the EXACT same DQL the related-collection endpoint runs.** Rather
 * than hand-translate the filter vocabulary into a parallel native handler, the inner
 * scoped + FILTERED query is built as a normal DQL {@see QueryBuilder} — the parent-scope
 * predicate, plus the shared {@see CriteriaApplier} driving the {@see DoctrineFilterHandler}
 * (the #1 DQL filter executor the related endpoint and the in-memory witness both mirror).
 * Its SQL is read via {@see Query::getSQL()} and wrapped with the window functions; the
 * generated SQL column aliases (the parent discriminator, the sort columns, the pk) are
 * READ off the {@see ResultSetMapping} Doctrine built for that query (never predicted), so
 * a filtered windowed include is witness-equivalent FOR FREE — it IS the same executor,
 * just wrapped for the window. The sort is NOT applied to the inner
 * query (the outer window re-orders); the window ORDER BY is emitted from the read aliases.
 *
 * Two discriminator shapes mirror {@see RelationScope}:
 *  - **Inverse-FK OneToMany** (and a foreign-key read) — the related entity is the inner
 *    DQL ROOT, scoped by the owning FK `IN` the page with the FK projected as
 *    `jsonapi_parent_id`;
 *  - **Owning-side / many-to-many** — the PARENT is the inner DQL root and the related
 *    collection is joined as `related`.
 *
 * Either way the inner query selects scalars only: the parent id, the related id and
 * each sort column, so the window sorts narrow rows however wide the entity is
 * ({@see IdsFirstQuery}). The distinct related entities then load by id in ONE further
 * query, the related type's extensions applied for the load, and re-associate per row.
 *
 * Hydration is a Doctrine `NativeQuery` reusing the INNER query's {@see ResultSetMapping}
 * (it maps the projected scalars) extended with the rn/total scalars; the outer `SELECT *` re-exposes the inner generated aliases so the RSM still
 * maps them. Parameters are rebound by ORDINAL — {@see Query::getSQL()} emits positional
 * `?` placeholders, so the inner DQL params are bound at the SQL positions
 * {@see ParserResult::getParameterMappings()} reports (carrying each param's DBAL type),
 * and the row cap binds at the next ordinal.
 *
 * Bounded + true total: every returned row carries `jsonapi_rn <= :limit` (so at most
 * `limit` rows per parent are fetched), and `jsonapi_total` = `COUNT(*) OVER` the FULL
 * partition (independent of the limit) — the real pre-window per-parent cardinality
 * that feeds the relationship-pagination total. A non-countable relation emits NO total
 * (the count-free contract): it bounds `jsonapi_rn <= :limit + 1` instead and reads the
 * surplus row as the `hasMore` probe.
 *
 * Determinism: a partition scan has no inherent order, so the ORDER BY appends a PK
 * tiebreak (`<sort cols>, r.<pk> ASC`) — the SAME tiebreak the in-memory witness now
 * appends on its batch/window path ({@see \haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider}),
 * so the two are provably identical on ties. NULL ordering reuses the keyset path's
 * portable `CASE WHEN c IS NULL` term so a nullable sort matches PHP's `null <=> value`.
 *
 * The native path serves a filtered and an unfiltered windowed include alike, with the
 * related type's query extensions applied to the inner query ({@see RelatedExtensions}).
 * A cursor window ordered by a custom keyset sort selects the sort's expression into the
 * inner query as that level's scalar and orders by it like a column, and so does an offset
 * window ordered by an {@see OrdersQueryBuilder}. Only a polymorphic or composite shape,
 * `window_functions: off`, any other custom sort on a numbered window, or an expression
 * the inner query can't take routes to the per-parent bounded fallback in the provider.
 */
final class WindowedRelationBatch
{
    /**
     * The scalar a window selects a linkage's alternate key under.
     */
    private const string ALTERNATE_KEY_ALIAS = 'jsonapi_alternate_key';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly IdEncoderResolver $idEncoders,
        private readonly CriteriaApplier $applier,
        private readonly DoctrineFilterHandler $filterHandler,
        private readonly DoctrineSortHandler $sortHandler,
        private readonly KeysetResolver $keysetResolver,
        private readonly CursorTokenMinter $minter,
        private readonly DoctrineIdentifiers $ids,
        private readonly IdsFirstQuery $idsFirst,
        private readonly ?DoctrineAlternateKeys $keys = null,
    ) {}

    /**
     * Runs the native windowed batch for one to-many relation across the page of
     * parents and returns the per-parent windowed {@see CollectionResult}s keyed by
     * parent wire id.
     *
     * @param list<object> $parents     the page of parents (non-empty)
     * @param class-string $relatedClass
     *
     * @return ?RelatedBatch null when a directive is a custom sort other than an {@see OrdersQueryBuilder}, or one whose expression the inner query can't take, which the caller reads per parent
     *
     * @throws \RuntimeException when the native query fails (an engine without window
     *                           functions on the default `on` setting — set
     *                           `json_api.doctrine.window_functions: false`)
     */
    public function fetch(
        string $parentType,
        array $parents,
        string $relatedType,
        string $relatedClass,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        RelatedExtensions $extensions,
        ?ForeignKeyScope $foreignKey = null,
    ): ?RelatedBatch {
        $window = $criteria->window;
        \assert($window instanceof \haddowg\JsonApi\Pagination\OffsetWindow);

        // The sort directives the window ORDER BY emits — resolved (and validated) once,
        // exactly as the per-parent path resolves them, so the native path selects the
        // SAME members as the witness. A custom sort has no column the window can read, so
        // the caller reads it per parent.
        $sortDirectives = $this->sortDirectives($criteria);
        if ($sortDirectives === null) {
            return null;
        }

        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        // A foreign key scopes the related rows itself, so the parents need not be entities.
        $parentMetadata = $foreignKey === null ? $this->entityManager->getClassMetadata($parents[0]::class) : null;

        // The include path's count opt-in rides the criteria (the RelationshipWindowBatcher
        // sets `wantsCount: $relation->isCountable()`), so the
        // native batch reads it uniformly with the per-parent tail.
        $countable = $criteria->wantsCount;
        // A non-countable relation is count-free: bound rn <= limit+1 and read the
        // surplus row per parent as the hasMore probe. A countable one bounds rn <=
        // offset+limit (the offset window's last row) and reads jsonapi_total.
        $rowCap = $countable ? ($window->offset + $window->limit) : ($window->offset + $window->limit + 1);

        // The inner RSM types the jsonapi_parent_id scalar from the IDENTITY / field
        // projection itself, so the batch never re-declares the parent id type here.
        $shape = $this->shapeFor($foreignKey, $parentMetadata, $relatedMetadata, $relation);
        $parentIds = $parentMetadata === null ? [] : $this->parentStorageIds($parents, $parentMetadata);

        // The sort is NOT applied to the inner DQL (the outer window re-orders); the window
        // ORDER BY references the read aliases.
        // Build the inner scoped + FILTERED DQL query with the EXISTING machinery: the
        // parent-scope predicate, plus the shared CriteriaApplier driving the #1 DQL
        // filter executor. Apply ONLY the filters (a sort-stripped criteria), so the
        // inner query carries no ORDER BY to strip.
        $builder = $this->innerQuery($shape, $relatedClass, $parentMetadata, $parentIds, $sortDirectives, $criteria, $extensions);
        // A linkage rendered by identifier reads the related alternate key in this query,
        // so no row loads after it.
        $alternate = $criteria->identifiersOnly ? $this->keys?->field($relatedType) : null;
        if ($alternate !== null) {
            $this->idsFirst->selectScalars($builder, [self::ALTERNATE_KEY_ALIAS => 'related.' . $alternate]);
        }
        $query = $builder->getQuery();
        try {
            $innerSql = $query->getSQL();
        } catch (QueryException $e) {
            // An order expression the inner query can't take is read per parent instead.
            if (\array_filter($sortDirectives, static fn(SortDirective $d): bool => $d->sort instanceof OrdersQueryBuilder) !== []) {
                return null;
            }

            throw $e;
        }
        \assert(\is_string($innerSql));

        $innerRsm = $this->reflectResultSetMapping($query);
        $parameterMappings = $this->reflectParameterMappings($query);

        $parentAlias = $this->scalarAlias($innerRsm, BatchScope::PARENT_DISCRIMINATOR_ALIAS);
        $orderBy = $this->orderBy($innerRsm, $sortDirectives);

        $totalSelect = $countable
            ? \sprintf(', COUNT(*) OVER (PARTITION BY w.%s) AS jsonapi_total', $parentAlias)
            : '';

        // Strip a trailing inner ORDER BY defensively (the inner DQL carries no sort, but
        // a related extension or the filter handler never adds one either — this keeps the
        // wrap robust). The window re-orders, so a leftover inner ORDER BY is redundant.
        $strippedInner = (string) \preg_replace('/\s+ORDER BY .*$/is', '', $innerSql);

        $sql = \sprintf(
            'SELECT * FROM (SELECT w.*, ROW_NUMBER() OVER (PARTITION BY w.%s ORDER BY %s) AS jsonapi_rn%s FROM (%s) w) x WHERE x.jsonapi_rn <= ?',
            $parentAlias,
            $orderBy,
            $totalSelect,
            $strippedInner,
        );

        // Reuse the inner RSM (it already maps every entity column + the projected
        // scalars) and append the window scalars; the outer SELECT * re-exposes the inner
        // aliases so the RSM still maps them.
        $innerRsm->addScalarResult('jsonapi_rn', 'rn', 'integer');
        if ($countable) {
            $innerRsm->addScalarResult('jsonapi_total', 'total', 'integer');
        }

        $native = $this->entityManager->createNativeQuery($sql, $innerRsm);
        $this->rebindParameters($native, $query, $parameterMappings, $rowCap);

        /** @var list<array<int|string, mixed>> $rows */
        $rows = $this->runOrThrow($native);

        $wireIdOf = $this->wireIdReader($foreignKey, $parentType, $parentMetadata, $parents);
        if ($alternate !== null) {
            return $this->partitionIdentifiers($rows, $wireIdOf, $window, $countable, $relatedType, $relatedMetadata, $alternate);
        }

        return $this->partition($rows, $wireIdOf, $window, $countable, $this->relatedLoader($relatedClass, $shape, $extensions), $relatedMetadata);
    }

    /**
     * {@see partition()} for a linkage rendered by identifier: each page's members are
     * {@see IdentifiedMember} values carrying the alternate key each row selected, and no
     * row loads. A member a join repeats is kept once, first where it falls.
     *
     * @param list<array<int|string, mixed>> $rows
     * @param \Closure(mixed): ?string       $wireIdOf
     * @param ClassMetadata<object>          $relatedMetadata
     */
    private function partitionIdentifiers(
        array $rows,
        \Closure $wireIdOf,
        \haddowg\JsonApi\Pagination\OffsetWindow $window,
        bool $countable,
        string $relatedType,
        ClassMetadata $relatedMetadata,
        string $alternate,
    ): RelatedBatch {
        $byRn = [];
        $hasMore = [];
        $totals = [];
        foreach ($rows as $row) {
            $wireId = $wireIdOf($row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null);
            $rn = $row['rn'] ?? null;
            if ($wireId === null || !\is_numeric($rn)) {
                continue;
            }

            $byRn[$wireId] ??= [];
            $total = $row['total'] ?? null;
            $totals[$wireId] = \is_numeric($total) ? (int) $total : 0;
            if ((int) $rn > $window->offset + $window->limit) {
                $hasMore[$wireId] = true;
            } elseif ((int) $rn > $window->offset) {
                $member = $this->keys?->wireIdOfValue($relatedType, $relatedMetadata, $alternate, $row[self::ALTERNATE_KEY_ALIAS] ?? null);
                if ($member !== null) {
                    $byRn[$wireId][(int) $rn] = $member;
                }
            }
        }

        $results = [];
        foreach ($byRn as $wireId => $page) {
            \ksort($page);
            $items = [];
            foreach (\array_unique($page) as $member) {
                $items[] = new IdentifiedMember($relatedType, $member);
            }
            $results[$wireId] = $countable
                ? new CollectionResult($items, total: $totals[$wireId] ?? 0, windowed: true)
                : new CollectionResult($items, total: null, windowed: true, hasMore: isset($hasMore[$wireId]));
        }

        return new RelatedBatch($results);
    }

    /**
     * Runs the native windowed batch for a CURSOR (keyset) included relation — the N→1
     * collapse of the per-parent keyset loop. An include carries no cursor
     * token (the profile pins the included page to page 1), so this is a boundaryless FIRST
     * cursor page per parent: it wraps the SAME derived-table `ROW_NUMBER() OVER (PARTITION
     * BY <parent FK> ORDER BY <keyset>)` the offset {@see fetch()} builds, with only two
     * differences — the ORDER BY is driven by the resolved {@see KeysetColumn}s (the forced
     * NULL=largest `CASE WHEN … IS NULL …` term, the deduped PK tiebreak carrying the last
     * active directive's direction — NOT a hardcoded id ASC), and there is NO `COUNT(*) OVER`
     * (a cursor page is count-free by definition, so the window probes `jsonapi_rn <= limit +
     * 1` for the `hasMore` signal). There is NO keyset `WHERE` — the boundaryless first page
     * needs no `applyAfter`, so a bounded page is routed to the per-parent fallback upstream.
     *
     * Per parent the boundary rows mint a forward cursor through the SAME
     * {@see CursorTokenMinter} + row-value reader the per-parent path ({@see DoctrineDataProvider::runCursor()})
     * uses, so the single window is byte-identical to the per-parent minting.
     *
     * @param list<object> $parents      the page of parents (non-empty)
     * @param class-string $relatedClass
     *
     * @return ?RelatedBatch null when a custom level's expression is one the inner query can't take, which the caller reads per parent
     *
     * @throws \RuntimeException when the native query fails (an engine without window functions)
     */
    public function fetchCursor(
        string $parentType,
        array $parents,
        string $relatedType,
        string $relatedClass,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        CursorWindow $window,
        RelatedExtensions $extensions,
        ?ForeignKeyScope $foreignKey = null,
    ): ?RelatedBatch {
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $parentMetadata = $foreignKey === null ? $this->entityManager->getClassMetadata($parents[0]::class) : null;

        // The keyset columns (active sort + the deduped PK tiebreak) from the ONE core
        // resolver the per-parent keyset path (runCursor) and the in-memory witness use, so
        // the single window orders byte-identically. The PK tiebreak direction rides the last
        // active directive, never a hardcoded id ASC (unlike the offset path's tiebreak).
        [$columns] = $this->applier->keysetColumns($criteria, $this->keysetResolver->resolve(
            $criteria->queryParameters->sort,
            $criteria->sorts,
            $criteria->defaultSort,
            $relatedMetadata->getSingleIdentifierFieldName(),
            request: $criteria->request,
        ));

        // Feed the keyset columns to the SAME inner-query projection the offset path uses:
        // every shape projects each as a `jsonapi_sort_%d` scalar the window ORDER BY reads
        // back. The PK is one of the columns, so it projects and orders like any other
        // keyset column.
        $directives = $this->keysetSortDirectives($columns);

        $shape = $this->shapeFor($foreignKey, $parentMetadata, $relatedMetadata, $relation);
        $parentIds = $parentMetadata === null ? [] : $this->parentStorageIds($parents, $parentMetadata);

        $builder = $this->innerQuery($shape, $relatedClass, $parentMetadata, $parentIds, $directives, $criteria, $extensions);

        // A custom level has no column on the related entity, so its expression is
        // selected as the level's scalar for the window to order by.
        $keyset = new DoctrineKeyset($relatedMetadata, 'related', sorts: $this->sortHandler, ids: $this->ids);
        $custom = false;
        foreach ($columns as $i => $column) {
            if ($column->sort !== null) {
                $keyset->selectAs($builder, $column, DoctrineKeyset::windowAlias($i));
                $custom = true;
            }
        }

        $query = $builder->getQuery();
        try {
            $innerSql = $query->getSQL();
        } catch (QueryException $e) {
            // An expression the inner query can't take is read per parent instead.
            if ($custom) {
                return null;
            }

            throw $e;
        }
        \assert(\is_string($innerSql));

        $innerRsm = $this->reflectResultSetMapping($query);
        $parameterMappings = $this->reflectParameterMappings($query);

        $parentAlias = $this->scalarAlias($innerRsm, BatchScope::PARENT_DISCRIMINATOR_ALIAS);
        $orderBy = $this->orderByKeyset($innerRsm, $columns);

        // A cursor page is count-free by definition (a CursorPaginator never counts), so the
        // window probes limit + 1 per partition for the hasMore signal — no COUNT(*) OVER.
        $rowCap = $window->limit + 1;

        $strippedInner = (string) \preg_replace('/\s+ORDER BY .*$/is', '', $innerSql);

        $sql = \sprintf(
            'SELECT * FROM (SELECT w.*, ROW_NUMBER() OVER (PARTITION BY w.%s ORDER BY %s) AS jsonapi_rn FROM (%s) w) x WHERE x.jsonapi_rn <= ?',
            $parentAlias,
            $orderBy,
            $strippedInner,
        );

        $innerRsm->addScalarResult('jsonapi_rn', 'rn', 'integer');

        $native = $this->entityManager->createNativeQuery($sql, $innerRsm);
        $this->rebindParameters($native, $query, $parameterMappings, $rowCap);

        /** @var list<array<int|string, mixed>> $rows */
        $rows = $this->runOrThrow($native);

        return $this->partitionCursor($rows, $this->wireIdReader($foreignKey, $parentType, $parentMetadata, $parents), $window, $this->relatedLoader($relatedClass, $shape, $extensions), $relatedMetadata, $columns, $keyset);
    }

    /**
     * Whether this Doctrine release still exposes the internal {@see Query} methods the
     * native reads go through. When it does not, a caller that can read another way should.
     */
    public static function readsQueryInternals(): bool
    {
        foreach (['getResultSetMapping', 'parse'] as $method) {
            if (!\method_exists(Query::class, $method)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Wraps an inner query in the per-parent `ROW_NUMBER` window and returns its rows, at
     * most `$rowCap` per parent, each carrying `rn` and, when `$countable`, the parent's
     * whole `total`. The inner query projects the parent id under
     * {@see BatchScope::PARENT_DISCRIMINATOR_ALIAS}, the related id under
     * {@see BatchScope::RELATED_DISCRIMINATOR_ALIAS}, and each `$orderBy` result alias.
     * The window orders by those aliases, then the related id ascending.
     *
     * The pivot batch reads through this with `$nullsLargest`, so each term orders NULL as
     * the largest value behind a `CASE WHEN ... IS NULL` term, as every page does. Without it
     * NULLs fall where the engine puts them, except in a term whose third element is true,
     * as an {@see OrdersQueryBuilder} orders.
     * The inner query selects scalars only, so the rows are scalars; the caller loads the
     * related rows by id.
     *
     * @param list<array{0: string, 1: bool, 2?: bool}> $orderBy result alias, whether it descends and whether its NULL is the largest value
     *
     * @return list<array<int|string, mixed>>
     */
    public function windowRows(QueryBuilder $inner, array $orderBy, int $rowCap, bool $countable, bool $nullsLargest = false): array
    {
        $query = $inner->getQuery();
        $innerSql = $query->getSQL();
        \assert(\is_string($innerSql));

        $innerRsm = $this->reflectResultSetMapping($query);
        $parameterMappings = $this->reflectParameterMappings($query);

        $parentAlias = $this->scalarAlias($innerRsm, BatchScope::PARENT_DISCRIMINATOR_ALIAS);
        $terms = [];
        foreach ($orderBy as $term) {
            [$resultAlias, $descending] = $term;
            $column = 'w.' . $this->scalarAlias($innerRsm, $resultAlias);
            // A keyset orders NULL as the largest value, as the cursor it mints expects.
            if ($nullsLargest || ($term[2] ?? false)) {
                $terms[] = \sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END %s', $column, $descending ? 'DESC' : 'ASC');
            }
            $terms[] = \sprintf('%s %s', $column, $descending ? 'DESC' : 'ASC');
        }
        $terms[] = \sprintf('w.%s ASC', $this->scalarAlias($innerRsm, BatchScope::RELATED_DISCRIMINATOR_ALIAS));

        $sql = \sprintf(
            'SELECT * FROM (SELECT w.*, ROW_NUMBER() OVER (PARTITION BY w.%s ORDER BY %s) AS jsonapi_rn%s FROM (%s) w) x WHERE x.jsonapi_rn <= ?',
            $parentAlias,
            \implode(', ', $terms),
            $countable ? \sprintf(', COUNT(*) OVER (PARTITION BY w.%s) AS jsonapi_total', $parentAlias) : '',
            (string) \preg_replace('/\s+ORDER BY .*$/is', '', $innerSql),
        );

        $innerRsm->addScalarResult('jsonapi_rn', 'rn', 'integer');
        if ($countable) {
            $innerRsm->addScalarResult('jsonapi_total', 'total', 'integer');
        }

        $native = $this->entityManager->createNativeQuery($sql, $innerRsm);
        $this->rebindParameters($native, $query, $parameterMappings, $rowCap);

        return $this->runOrThrow($native);
    }

    /**
     * The keyset's column levels as {@see SortByField} directives keyed by their position,
     * so the shared {@see innerQuery()} projection (the join-table shape's `jsonapi_sort_%d`
     * scalars) and {@see orderByKeyset()} index the SAME positions. A custom level is left
     * out; {@see fetchCursor()} selects its expression at its position itself. The PK
     * tiebreak is one of the columns (never a hardcoded append), so it projects and orders
     * like any other keyset column.
     *
     * @param list<KeysetColumn> $columns
     *
     * @return array<int, SortDirective>
     */
    private function keysetSortDirectives(array $columns): array
    {
        $directives = [];
        foreach ($columns as $i => $column) {
            if ($column->sort === null) {
                $directives[$i] = new SortDirective(SortByField::make($column->column, $column->column), $column->descending);
            }
        }

        return $directives;
    }

    /**
     * The cursor window ORDER BY: the resolved keyset columns over the GENERATED SQL aliases
     * READ off the inner query's {@see ResultSetMapping}, each a portable NULL=largest
     * `CASE WHEN c IS NULL THEN 1 ELSE 0 END` term then the column, both in the column's
     * direction — the SAME raw term the offset {@see orderBy()} and the per-parent
     * {@see \haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineKeyset::orderBy()} emit, so
     * SQL and the witness cannot drift (the disproven-blocker proof). Unlike
     * the offset ORDER BY there is NO trailing hardcoded PK tiebreak — the PK is the final
     * keyset column already, carrying the direction the last active directive resolved.
     *
     * @param list<KeysetColumn> $columns
     */
    private function orderByKeyset(ResultSetMapping $innerRsm, array $columns): string
    {
        $terms = [];
        foreach ($columns as $i => $column) {
            // Every level is projected as a scalar the inner query selects.
            $alias = 'w.' . $this->scalarAlias($innerRsm, DoctrineKeyset::windowAlias($i));
            $direction = $column->descending ? 'DESC' : 'ASC';

            $terms[] = \sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END %s', $alias, $direction);
            $terms[] = \sprintf('%s %s', $alias, $direction);
        }

        return \implode(', ', $terms);
    }

    /**
     * Groups the bounded native rows by parent, in `ROW_NUMBER` order, and mints each
     * parent's {@see CursorCollectionResult}: the `limit + 1` probe surplus proves a
     * further page, and the forward cursor is minted from the page's boundary rows'
     * `jsonapi_sort_<n>` values, the values the window ordered them by, as the per-parent
     * path mints from its ids query's rows. Only the page's related rows load, and a row
     * whose entity was deleted before its load still mints.
     *
     * @param list<array<int|string, mixed>> $rows
     * @param \Closure(mixed): ?string       $wireIdOf        the wire id of the parent a row's discriminator names
     * @param \Closure(): QueryBuilder       $loader          builds the query loading the related rows by id
     * @param ClassMetadata<object>          $relatedMetadata
     * @param list<KeysetColumn>             $columns
     * @param DoctrineKeyset                 $keyset          reads each level's value off its row
     */
    private function partitionCursor(
        array $rows,
        \Closure $wireIdOf,
        CursorWindow $window,
        \Closure $loader,
        ClassMetadata $relatedMetadata,
        array $columns,
        DoctrineKeyset $keyset,
    ): RelatedBatch {
        [$pages, $hasMore] = $this->pages($rows, $wireIdOf, 0, $window->limit, $loader, $relatedMetadata);

        $results = [];
        foreach ($pages as $wireId => $page) {
            $minted = $keyset->mint($this->minter, $window, $columns, $page, isset($hasMore[$wireId]), windowed: true);
            $results[$wireId] = new CursorCollectionResult(
                IdsFirstQuery::firstOccurrences(\array_column($page, 0)),
                $minted->cursorBefore,
                $minted->cursorAfter,
                $minted->hasPrevious,
                $minted->hasMore,
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * Each parent's page of the bounded native rows, by parent wire id in `ROW_NUMBER`
     * order: the rows numbered past `$offset` up to `$offset + $limit`, each with its
     * related entity loaded by id at index 0, or null when it didn't load. Every parent a
     * row names gets a page, and the related rows load in one query. Beside the pages,
     * whether a row numbered past the page proves a further one, and the `total` each
     * parent's rows carry, both by parent.
     *
     * @param list<array<int|string, mixed>> $rows
     * @param \Closure(mixed): ?string       $wireIdOf
     * @param \Closure(): QueryBuilder       $loader
     * @param ClassMetadata<object>          $relatedMetadata
     *
     * @return array{array<string, list<array<int|string, mixed>>>, array<string, true>, array<string, int>}
     */
    private function pages(array $rows, \Closure $wireIdOf, int $offset, int $limit, \Closure $loader, ClassMetadata $relatedMetadata): array
    {
        // The outer select carries no ORDER BY, so each parent's rows are put back in
        // row-number order by their `rn`.
        $byRn = [];
        $hasMore = [];
        $totals = [];
        foreach ($rows as $row) {
            $wireId = $wireIdOf($row[BatchScope::PARENT_DISCRIMINATOR_ALIAS] ?? null);
            $rn = $row['rn'] ?? null;
            if ($wireId === null || !\is_numeric($rn)) {
                continue;
            }

            $byRn[$wireId] ??= [];
            $total = $row['total'] ?? null;
            $totals[$wireId] = \is_numeric($total) ? (int) $total : 0;
            if ((int) $rn > $offset + $limit) {
                $hasMore[$wireId] = true;
            } elseif ((int) $rn > $offset) {
                $byRn[$wireId][(int) $rn] = $row;
            }
        }

        foreach ($byRn as $wireId => $page) {
            \ksort($page);
            $byRn[$wireId] = \array_values($page);
        }

        $pages = $this->idsFirst->attachGroups($byRn, $relatedMetadata, [$relatedMetadata->getSingleIdentifierFieldName() => BatchScope::RELATED_DISCRIMINATOR_ALIAS], $loader);

        return [$pages, $hasMore, $totals];
    }

    /**
     * The foreign-key shape when the relation reads through one, else the shape its
     * parent's mapping gives it ({@see resolveShape()}).
     *
     * @param ClassMetadata<object>|null $parentMetadata
     * @param ClassMetadata<object>      $relatedMetadata
     */
    private function shapeFor(?ForeignKeyScope $foreignKey, ?ClassMetadata $parentMetadata, ClassMetadata $relatedMetadata, RelationInterface $relation): WindowShape
    {
        if ($foreignKey !== null) {
            return WindowShape::foreignKey($foreignKey);
        }

        \assert($parentMetadata !== null);
        /** @var class-string $parentClass */
        $parentClass = $parentMetadata->getName();

        return $this->resolveShape($parentMetadata, $relatedMetadata, $relation, $parentClass);
    }

    /**
     * Reads a row's parent discriminator as the parent's wire id: through the foreign
     * key's parents, or the parent entity's id and its type's encoder.
     *
     * @param ClassMetadata<object>|null $parentMetadata
     * @param array<mixed>               $parents
     *
     * @return \Closure(mixed): ?string
     */
    private function wireIdReader(?ForeignKeyScope $foreignKey, string $parentType, ?ClassMetadata $parentMetadata, array $parents): \Closure
    {
        if ($foreignKey !== null) {
            return $foreignKey->wireIdOf(...);
        }

        \assert($parentMetadata !== null);

        // The parents' wire ids are read for all of them at once.
        return $this->keys !== null
            ? $this->keys->reader($parentType, $parentMetadata, \array_filter($parents, \is_object(...)) === [] ? [] : $this->parentStorageIds(\array_values(\array_filter($parents, \is_object(...))), $parentMetadata))
            : fn(mixed $raw): ?string => $this->wireId($raw, $parentType, $parentMetadata);
    }

    /**
     * Resolves the inner-query shape for the relation: the inverse-FK fast-path (the
     * related entity carries the owning FK) or the join-table / many-to-many shape (the
     * parent is the inner root, the related collection joined). Carries the field/class
     * names the inner DQL builder and the orderBy need. Mirrors {@see RelationScope}'s
     * two branches.
     *
     * @param ClassMetadata<object> $parentMetadata
     * @param ClassMetadata<object> $relatedMetadata
     * @param class-string          $parentClass
     */
    private function resolveShape(
        ClassMetadata $parentMetadata,
        ClassMetadata $relatedMetadata,
        RelationInterface $relation,
        string $parentClass,
    ): WindowShape {
        $property = $relation->column() ?? $relation->name();

        // Inverse-FK fast-path: a single-valued inverse association (the related entity
        // carries the owning FK). The related entity is the inner DQL root, scoped by the
        // owning FK; the FK is projected as the parent discriminator.
        $owningField = $this->inverseOwningField($parentMetadata, $property);
        if ($owningField !== null && $relatedMetadata->isSingleValuedAssociation($owningField)) {
            return WindowShape::inverseFk($owningField);
        }

        // Owning-side / many-to-many: the parent is the inner root, the related collection
        // joined; the inner DQL selects the (parentId, relatedId) scalar pairs + the sort
        // columns as scalars, partitioned by the parent id. The provider only routes a
        // batchable association here, so the property IS a parent association.
        if (!$parentMetadata->hasAssociation($property)) {
            throw new \LogicException(\sprintf(
                'The %s cannot natively window relationship "%s": it is not an inverse-FK to-many nor an owning many-to-many. Supply a custom DataProvider or set json_api.doctrine.window_functions: false.',
                self::class,
                $relation->name(),
            ));
        }

        return WindowShape::joinTable(
            property: $property,
            parentClass: $parentClass,
            parentIdField: $parentMetadata->getSingleIdentifierFieldName(),
            relatedIdField: $relatedMetadata->getSingleIdentifierFieldName(),
        );
    }

    /**
     * Builds the inner scoped + FILTERED DQL query (no sort — the outer window re-orders).
     * The foreign-key and inverse-FK shapes root on the related entity; the join-table
     * shape roots on the parent. Every shape selects scalars only: the parent
     * discriminator, the related id and each sort column, so the window sorts narrow rows
     * and the related rows load by id afterwards. The shared {@see CriteriaApplier} pushes
     * the criteria FILTERS down on the related alias through the #1 DQL filter executor
     * (sort stripped).
     *
     * @param class-string               $relatedClass
     * @param ClassMetadata<object>|null $parentMetadata `null` for the foreign-key shape
     * @param list<mixed>                $parentIds
     * @param array<int, SortDirective> $sortDirectives
     */
    private function innerQuery(
        WindowShape $shape,
        string $relatedClass,
        ?ClassMetadata $parentMetadata,
        array $parentIds,
        array $sortDirectives,
        CollectionCriteria $criteria,
        RelatedExtensions $extensions,
    ): QueryBuilder {
        $relatedMetadata = $this->entityManager->getClassMetadata($relatedClass);
        $pairRelatedClass = null;

        if ($shape->foreignKey !== null) {
            $builder = $this->entityManager
                ->getRepository($relatedClass)
                ->createQueryBuilder('related');
            $shape->foreignKey->scope($builder, 'related', select: true);
        } elseif (!$shape->isJoinTable()) {
            \assert($parentMetadata !== null);
            $owningField = $shape->owningField;
            \assert($owningField !== null);

            $builder = $this->entityManager
                ->getRepository($relatedClass)
                ->createQueryBuilder('related')
                ->addSelect(\sprintf('IDENTITY(related.%s) AS %s', $owningField, BatchScope::PARENT_DISCRIMINATOR_ALIAS))
                ->andWhere(\sprintf('IDENTITY(related.%s) IN (:jsonapi_parent_ids)', $owningField));
            $this->ids->bindList($builder, 'jsonapi_parent_ids', $parentMetadata, $parentIds);
        } else {
            \assert($parentMetadata !== null);
            $property = $shape->property;
            $parentClass = $shape->parentClass;
            \assert($property !== null && $parentClass !== null);

            $builder = $this->entityManager->createQueryBuilder()
                ->select(\sprintf('%s AS %s', DoctrineIdentifiers::path($parentMetadata, 'parent'), BatchScope::PARENT_DISCRIMINATOR_ALIAS))
                ->from($parentClass, 'parent')
                ->innerJoin(\sprintf('parent.%s', $property), 'related')
                ->where(DoctrineIdentifiers::path($parentMetadata, 'parent') . ' IN (:jsonapi_parent_ids)');
            $this->ids->bindList($builder, 'jsonapi_parent_ids', $parentMetadata, $parentIds);
            // The join to the relation is the scope: one row per (parent, member) pair.
            IdsFirstQuery::ownJoin($builder, 'related');
            $pairRelatedClass = $relatedClass;
        }

        $this->applier->withResolvedSorts($criteria, $sortDirectives, $this->sortHandler, fn(array $resolved) => $this->selectSorts($builder, $relatedMetadata, $resolved));
        $builder = $extensions->scope($builder, 'related', $pairRelatedClass);
        $builder = $this->applier->apply($this->filtersOnly($criteria), $builder, $this->filterHandler, $this->sortHandler, 'related');
        $this->idsFirst->selectScalars($builder, [BatchScope::RELATED_DISCRIMINATOR_ALIAS => DoctrineIdentifiers::path($relatedMetadata, 'related')]);

        return $builder;
    }

    /**
     * Projects each sort field, or {@see OrdersQueryBuilder} expression, as a
     * `jsonapi_sort_<n>` scalar the window ORDER BY reads back off the RSM, since the inner
     * query selects no entity.
     *
     * @param ClassMetadata<object>     $relatedMetadata
     * @param array<int, SortDirective> $sortDirectives
     */
    private function selectSorts(QueryBuilder $builder, ClassMetadata $relatedMetadata, array $sortDirectives): void
    {
        foreach ($sortDirectives as $i => $directive) {
            $sort = $directive->sort;
            if ($sort instanceof OrdersQueryBuilder) {
                $builder->addSelect(\sprintf('%s AS %s', $this->sortHandler->queryExpression($sort, $builder, 'related')->dqlFor(0), DoctrineKeyset::windowAlias($i)));

                continue;
            }
            \assert($sort instanceof SortByField);
            $column = match (true) {
                // A sort reaching through relations reads the column its scoped joins reach.
                $sort->through !== null => $this->sortHandler->keysetExpression($sort, $builder, 'related')->dql,
                $sort->column === $relatedMetadata->getSingleIdentifierFieldName() => DoctrineIdentifiers::path($relatedMetadata, 'related'),
                default => 'related.' . $sort->column,
            };
            $type = $sort->through === null && $relatedMetadata->hasField($sort->column) ? $relatedMetadata->getTypeOfField($sort->column) : null;
            // A cursor mints from this value, so it is read as DoctrineKeyset reads it.
            $column = $type !== null && DoctrineKeyset::converts($type, $this->ids->platform()) ? DoctrineKeyset::raw($column) : $column;
            $builder->addSelect(\sprintf('%s AS %s', $column, DoctrineKeyset::windowAlias($i)));
        }
    }

    /**
     * The window ORDER BY: the resolved sort columns (each a portable NULL=largest
     * `CASE WHEN c IS NULL` term then the column, as every ordering path places null) over the projected sort scalars' SQL
     * aliases READ off the inner query's {@see ResultSetMapping}, plus a trailing related
     * id tiebreak so the partition scan is deterministic — the same tiebreak the witness
     * appends.
     *
     * @param array<int, SortDirective> $sortDirectives
     */
    private function orderBy(ResultSetMapping $innerRsm, array $sortDirectives): string
    {
        $terms = [];
        foreach ($sortDirectives as $i => $directive) {
            $column = 'w.' . $this->scalarAlias($innerRsm, DoctrineKeyset::windowAlias($i));
            $direction = $directive->descending ? 'DESC' : 'ASC';

            // Null is the largest value, as on every ordering path: a leading CASE WHEN c IS
            // NULL term in the same direction, then the column.
            $terms[] = \sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END %s', $column, $direction);
            $terms[] = \sprintf('%s %s', $column, $direction);
        }

        $terms[] = 'w.' . $this->scalarAlias($innerRsm, BatchScope::RELATED_DISCRIMINATOR_ALIAS) . ' ASC';

        return \implode(', ', $terms);
    }

    /**
     * The generated SQL column alias a projected scalar result (`$resultAlias`) maps to,
     * by REVERSE lookup on the public `scalarMappings` (sqlColAlias => resultAlias) — the
     * parent/related discriminators and the sort scalars are scalar projections, not entity
     * fields, so they are not in the field-alias map.
     */
    private function scalarAlias(ResultSetMapping $rsm, string $resultAlias): string
    {
        $alias = \array_search($resultAlias, $rsm->scalarMappings, true);
        if (!\is_string($alias)) {
            throw new \LogicException(\sprintf(
                'The %s cannot resolve the generated SQL alias for the projected scalar "%s" off the inner query.',
                self::class,
                $resultAlias,
            ));
        }

        return $alias;
    }

    /**
     * A sort-stripped, window-less copy of `$criteria` so the shared applier applies only
     * its FILTERS on the inner query (the outer window owns the order). Mirrors
     * {@see DoctrineDataProvider::filtersOnly()}.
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
     * Reflects the inner query's {@see ResultSetMapping} — there is no public accessor
     * (`Query::getResultSetMapping()` is protected at every layer; only
     * `setResultSetMapping()` is public), so the supported-but-internal route is reflection
     * on the protected method. `getSQL()` already triggered + cached the parse, so the
     * reflected RSM is the SAME parse (no double parse, no extra query). Pinned to the ORM
     * 3.x line.
     */
    private function reflectResultSetMapping(Query $query): ResultSetMapping
    {
        $this->assertReflectable('getResultSetMapping');

        $method = new \ReflectionMethod(Query::class, 'getResultSetMapping');
        $method->setAccessible(true);
        $rsm = $method->invoke($query);
        \assert($rsm instanceof ResultSetMapping);

        return $rsm;
    }

    /**
     * Reflects the inner query's named-DQL-param => SQL-position map (0-based positions)
     * off the {@see ParserResult} of the private `Query::parse()` (the SAME cached parse
     * `getSQL()` used). `getSQL()` emits POSITIONAL `?` placeholders, so the named DQL
     * params are rebound by ordinal at these positions.
     *
     * @return array<string, list<int>>
     */
    private function reflectParameterMappings(Query $query): array
    {
        $this->assertReflectable('parse');

        $method = new \ReflectionMethod(Query::class, 'parse');
        $method->setAccessible(true);
        $parserResult = $method->invoke($query);
        \assert($parserResult instanceof ParserResult);

        /** @var array<string, list<int>> $mappings */
        $mappings = $parserResult->getParameterMappings();

        return $mappings;
    }

    /**
     * Fast-fails with an actionable message if a future Doctrine release drops the
     * internal {@see Query} method this batch reflects on (the supported workaround is
     * the portable per-parent fallback). Without this guard a missing method surfaces
     * as a bare {@see \ReflectionException} that never names the cause or the fix.
     */
    private function assertReflectable(string $method): void
    {
        if (\method_exists(Query::class, $method)) {
            return;
        }

        throw new \LogicException(\sprintf(
            'The windowed-include row-number batch reads the inner query through the internal %s::%s(), which this Doctrine ORM version no longer exposes. Set the bundle config "json_api.doctrine.window_functions" to "off" to use the portable per-parent fallback, or pin doctrine/orm to a compatible release.',
            Query::class,
            $method,
        ));
    }

    /**
     * Rebinds the inner DQL query's parameters onto the native query by ORDINAL (the
     * wrapped SQL is positional `?`): each ORM parameter binds at the 1-based ordinal of
     * each SQL position {@see reflectParameterMappings()} reports, carrying its DBAL type
     * (so an `ArrayParameterType` IN-list and a `STRING` LIKE bind correctly). The row cap
     * (`:limit`, the outer `WHERE jsonapi_rn <= ?`) binds at the next ordinal.
     *
     * @param array<string, list<int>> $parameterMappings
     */
    private function rebindParameters(\Doctrine\ORM\NativeQuery $native, Query $query, array $parameterMappings, ?int $rowCap): void
    {
        $maxPosition = -1;
        foreach ($query->getParameters() as $parameter) {
            $positions = $parameterMappings[$parameter->getName()] ?? [];
            foreach ($positions as $position) {
                $native->setParameter($position + 1, $parameter->getValue(), $this->parameterType($parameter->getType()));
                $maxPosition = \max($maxPosition, $position);
            }
        }

        // The row cap binds at the next ordinal (max SQL position + 2, 1-based).
        if ($rowCap !== null) {
            $native->setParameter($maxPosition + 2, $rowCap);
        }
    }

    /**
     * Narrows a DQL parameter's bound type (declared `mixed` on
     * {@see \Doctrine\ORM\Query\Parameter::getType()}) to the union
     * {@see \Doctrine\ORM\AbstractQuery::setParameter()} accepts, so the rebind carries the
     * exact DBAL type (an `ArrayParameterType` IN-list, a `ParameterType`/named string
     * type). An unexpected type binds untyped (null) — DBAL then infers from the value.
     */
    private function parameterType(mixed $type): ArrayParameterType|\Doctrine\DBAL\ParameterType|string|int|null
    {
        if ($type instanceof ArrayParameterType || $type instanceof \Doctrine\DBAL\ParameterType) {
            return $type;
        }

        return \is_string($type) || \is_int($type) ? $type : null;
    }

    /**
     * Builds the query that loads the window's related rows by id, the related type's
     * extensions applied: under {@see QueryPurpose::IncludeHydration} for the join-table
     * shape, as the pair query's load does, else under the
     * {@see QueryPurpose::FetchRelatedCollection} its window reported.
     *
     * @param class-string $relatedClass
     *
     * @return \Closure(): QueryBuilder
     */
    private function relatedLoader(string $relatedClass, WindowShape $shape, RelatedExtensions $extensions): \Closure
    {
        return $extensions->loader($relatedClass, $shape->isJoinTable() ? QueryPurpose::IncludeHydration : QueryPurpose::FetchRelatedCollection, 'related');
    }

    /**
     * Builds each parent's {@see CollectionResult} from the bounded native rows: its page
     * of entities in row order, with the real per-parent total (countable) or a
     * count-free `hasMore` from the surplus probe row (non-countable). Only the page's
     * related rows load. A row whose entity was deleted before its load is left out, so
     * the page comes back one short without hiding the pages after it.
     *
     * @param list<array<int|string, mixed>> $rows
     * @param \Closure(mixed): ?string       $wireIdOf        the wire id of the parent a row's discriminator names
     * @param \Closure(): QueryBuilder       $loader          builds the query loading the related rows by id
     * @param ClassMetadata<object>          $relatedMetadata
     */
    private function partition(
        array $rows,
        \Closure $wireIdOf,
        \haddowg\JsonApi\Pagination\OffsetWindow $window,
        bool $countable,
        \Closure $loader,
        ClassMetadata $relatedMetadata,
    ): RelatedBatch {
        [$pages, $hasMore, $totals] = $this->pages($rows, $wireIdOf, $window->offset, $window->limit, $loader, $relatedMetadata);

        $results = [];
        foreach ($pages as $wireId => $page) {
            $items = IdsFirstQuery::firstOccurrences(\array_column($page, 0));
            $results[$wireId] = $countable
                ? new CollectionResult($items, total: $totals[$wireId] ?? 0, windowed: true)
                : new CollectionResult($items, total: null, windowed: true, hasMore: isset($hasMore[$wireId]));
        }

        return new RelatedBatch($results);
    }

    /**
     * The resolved sort directives for the relation's windowed set: the requested
     * `?sort` (validated against the declared vocabulary) when present, else the related
     * resource's default sort. Mirrors {@see \haddowg\JsonApiBundle\DataProvider\CriteriaApplier}'s
     * resolution so the native ORDER BY selects the SAME members as the witness.
     *
     * @return ?list<SortDirective> null when a directive is a custom sort the window can't read
     */
    private function sortDirectives(CollectionCriteria $criteria): ?array
    {
        $requested = $criteria->queryParameters->sort;
        if ($requested === []) {
            return $this->fieldSortsOnly($criteria->defaultSort);
        }

        // Validate the requested sort against the declared vocabulary EXACTLY as
        // CriteriaApplier::applySorts does, so an unknown/unsupported sort is the
        // endpoint's same 400 on the native path (not a silently-dropped directive).
        return $this->fieldSortsOnly(SortMatcher::directives($requested, $criteria->sorts, $criteria->request));
    }

    /**
     * `$directives` when every one sorts by a {@see SortByField} (a column + direction the
     * native window can express) or an {@see OrdersQueryBuilder}, whose expression it
     * selects, else null: any other custom sort is read per parent.
     *
     * @param list<SortDirective> $directives
     *
     * @return ?list<SortDirective>
     */
    private function fieldSortsOnly(array $directives): ?array
    {
        foreach ($directives as $directive) {
            if (!$directive->sort instanceof SortByField && !$directive->sort instanceof OrdersQueryBuilder) {
                return null;
            }
        }

        return $directives;
    }

    /**
     * The owning-side field on the related entity for an inverse-side association on the
     * parent (the FK an inverse OneToMany is `mappedBy`), or null when the parent's
     * association is owning-side / many-to-many. Mirrors {@see RelationScope}.
     *
     * @param ClassMetadata<object> $parentMetadata
     */
    private function inverseOwningField(ClassMetadata $parentMetadata, string $property): ?string
    {
        if (!$parentMetadata->isAssociationInverseSide($property)) {
            return null;
        }

        return $parentMetadata->getAssociationMappedByTargetField($property);
    }

    /**
     * The parent ids (the `:jsonapi_parent_ids` IN-list), bound through the id's Doctrine
     * type by {@see DoctrineIdentifiers::bindList()}.
     *
     * @param list<object>          $parents
     * @param ClassMetadata<object> $parentMetadata
     *
     * @return list<mixed>
     */
    private function parentStorageIds(array $parents, ClassMetadata $parentMetadata): array
    {
        return \array_map(fn(object $parent): mixed => $this->ids->valueOf($parentMetadata, $parent), $parents);
    }

    /**
     * The parent's wire id for a native row's `jsonapi_parent_id` value, encoded through
     * the parent type's id encoder exactly as
     * {@see DoctrineDataProvider::partitionByParent()} keys the DQL batch, so the two
     * batch shapes key on identical wire ids.
     *
     * @param ClassMetadata<object> $parentMetadata
     */
    private function wireId(mixed $storageKey, string $parentType, ClassMetadata $parentMetadata): ?string
    {
        return $this->ids->wireId($parentMetadata, $storageKey, $this->idEncoders->encoderFor($parentType));
    }

    /**
     * Executes the native query, wrapping a window-function failure (an engine without
     * ROW_NUMBER on the default `on` setting) in a signposted {@see \RuntimeException} —
     * a normal 500 the kernel.exception listener logs, pointing at the version floors and
     * the off switch. No platform pre-probe (that would be the forbidden auto-detection):
     * the throw surfaces at query time only.
     *
     * @return list<array<int|string, mixed>>
     */
    private function runOrThrow(\Doctrine\ORM\NativeQuery $query): array
    {
        try {
            /** @var list<array<int|string, mixed>> $rows */
            $rows = $query->getResult();

            return $rows;
        } catch (\Doctrine\DBAL\Exception $exception) {
            throw new \RuntimeException(
                'The bounded windowed-include batch requires SQL window functions '
                . '(ROW_NUMBER/COUNT OVER), which this database does not support. They '
                . 'need MySQL >= 8, MariaDB >= 10.2, SQLite >= 3.25, or any PostgreSQL. '
                . 'Set json_api.doctrine.window_functions: false to use the per-parent '
                . 'bounded fallback instead.',
                0,
                $exception,
            );
        }
    }
}
