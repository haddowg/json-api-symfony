<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\WindowExecutor;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\WindowInterface;

/**
 * Runs a list read as two queries: an ids query, then a load by id.
 *
 * The ids query is the read's own builder with its entity selects swapped for the root's
 * id. It keeps the filters, scopes, order and window, and every scalar the builder
 * selects: a sort's `HIDDEN` value, a keyset value a cursor reads, a pivot field, a
 * parent discriminator. So the database sorts narrow rows rather than whole entities,
 * and a row too wide for the sort buffer can't fail the read.
 *
 * Filters test relations with `EXISTS` and sorts join only to-ones, so only a join an
 * extension adds can repeat a row. When the ids query joins a to-many association, or an
 * entity by a condition of its own, it selects `DISTINCT` rows, with each order term
 * selected beside the id as the engines require. Otherwise it doesn't, since `DISTINCT`
 * can cost a temporary table.
 *
 * The load query is a fresh builder the caller roots on the entity with its extensions
 * applied, narrowed to the ids `IN (…)`, or by OR'd tuples for a composite id, at most
 * {@see LOAD_CHUNK} ids a query. The rows come back in the ids query's order. A row
 * deleted between the two queries holds null in place of its entity.
 *
 * @internal
 */
final class IdsFirstQuery
{
    /**
     * The result variable of each identifier field the ids query selects, suffixed with
     * the field's position.
     */
    public const string ID_ALIAS = 'jsonapi_row_id';

    /**
     * The most ids one load query reads.
     */
    public const int LOAD_CHUNK = 1000;

    /**
     * @var \WeakMap<Expr\Join, true>|null the joins {@see ownJoin()} marked
     */
    private static ?\WeakMap $ownJoins = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DoctrineIdentifiers $ids,
    ) {}

    /**
     * Every row `$builder` reads, in its order: the entity at index 0, null when it didn't
     * load, beside the scalars the builder selects, as Doctrine returns a mixed result.
     *
     * @param \Closure(): QueryBuilder $loader a fresh builder rooted on the entity, its extensions applied for the load
     *
     * @return list<array<int|string, mixed>>
     */
    public function rows(QueryBuilder $builder, \Closure $loader): array
    {
        $metadata = $this->rootMetadata($builder);

        /** @var list<array<int|string, mixed>> $idRows */
        $idRows = $this->idsQuery($builder)->getQuery()->getResult();

        return $this->attach($idRows, $metadata, $this->idAliases($metadata), $loader);
    }

    /**
     * The first `$limit` rows of `$builder`, which reads up to `$limit + 1`, as
     * {@see rows()} returns them, and whether a further row exists. Both are decided by the
     * ids query, so a row deleted before its load shortens the page without hiding the
     * rows after it. The surplus row's entity isn't loaded.
     *
     * @param \Closure(): QueryBuilder $loader
     *
     * @return array{list<array<int|string, mixed>>, bool}
     */
    public function probe(QueryBuilder $builder, \Closure $loader, int $limit): array
    {
        $metadata = $this->rootMetadata($builder);

        /** @var list<array<int|string, mixed>> $idRows */
        $idRows = $this->idsQuery($builder)->getQuery()->getResult();

        return [$this->attach(\array_slice($idRows, 0, $limit), $metadata, $this->idAliases($metadata), $loader), \count($idRows) > $limit];
    }

    /**
     * The items `$builder`, already filtered and sorted, reads through `$window`: the whole
     * set, a counted page, or a count-free page read one row past it, whose `hasMore` the
     * ids query decides. `$map` turns the rows, as {@see rows()} returns them, into items.
     *
     * @template T of object
     *
     * @param \Closure(): QueryBuilder                          $loader
     * @param \Closure(): int                                   $count  the filtered total
     * @param \Closure(list<array<int|string, mixed>>): list<T> $map
     *
     * @return CollectionResult<T>
     */
    public function window(QueryBuilder $builder, \Closure $loader, ?WindowInterface $window, bool $countable, \Closure $count, \Closure $map): CollectionResult
    {
        if ($window instanceof OffsetWindow && !$countable) {
            [$rows, $hasMore] = $this->probe((clone $builder)->setFirstResult($window->offset)->setMaxResults($window->limit + 1), $loader, $window->limit);

            return new CollectionResult($map($rows), total: null, windowed: true, hasMore: $hasMore);
        }

        $page = fn(int $offset, int $limit): array => $map($this->rows((clone $builder)->setFirstResult($offset)->setMaxResults($limit), $loader));

        // The executor probes only a count-free page, which is read above.
        return (new WindowExecutor())->run(
            $window,
            $countable,
            all: fn(): array => $map($this->rows($builder, $loader)),
            count: $count,
            page: $page,
            probe: $page,
        );
    }

    /**
     * `$builder` as its ids query: the root's id in place of the entity selects, and
     * `DISTINCT` rows when a join not marked with {@see ownJoin()} can repeat one.
     */
    public function idsQuery(QueryBuilder $builder): QueryBuilder
    {
        $metadata = $this->rootMetadata($builder);
        $alias = $builder->getRootAliases()[0] ?? throw new \LogicException('The list query has no root alias.');

        $selects = [];
        foreach ($this->idAliases($metadata) as $field => $resultAlias) {
            $selects[$resultAlias] = DoctrineIdentifiers::fieldPath($metadata, $alias, $field);
        }

        $ids = clone $builder;
        $this->tiebreakById($ids);
        $this->selectScalars($ids, $selects);

        return $ids;
    }

    /**
     * Marks `$builder`'s join under `$alias` as one its caller knows gives each root row
     * once, so {@see selectScalars()} doesn't select `DISTINCT` rows for it.
     */
    public static function ownJoin(QueryBuilder $builder, string $alias): void
    {
        /** @var array<string, list<Expr\Join>> $joins */
        $joins = $builder->getDQLPart('join');
        foreach ($joins as $list) {
            foreach ($list as $join) {
                if ($join->getAlias() === $alias) {
                    // Keyed by the join object, which a clone of the builder shares.
                    self::$ownJoins ??= new \WeakMap();
                    self::$ownJoins[$join] = true;
                }
            }
        }
    }

    /**
     * Orders `$builder`'s rows by the id of the entity under `$alias`, its root by default,
     * after whatever order it has, so rows tied on every sort column come back in id order
     * on every page: each id field ascending, unless the order already ends on an id
     * field. An unordered query is then ordered by id alone: a query selecting whole rows
     * scans the table in its stored order, but one selecting only ids can read a narrower
     * index instead and return them in that index's order.
     *
     * @param ClassMetadata<object>|null $metadata the metadata of the entity under `$alias`
     */
    public function tiebreakById(QueryBuilder $builder, ?ClassMetadata $metadata = null, ?string $alias = null): void
    {
        $metadata ??= $this->rootMetadata($builder);
        $alias ??= $builder->getRootAliases()[0] ?? throw new \LogicException('The list query has no root alias.');

        $paths = [];
        foreach ($metadata->getIdentifierFieldNames() as $field) {
            $paths[] = DoctrineIdentifiers::fieldPath($metadata, $alias, $field);
        }

        /** @var list<Expr\OrderBy> $orderBy */
        $orderBy = $builder->getDQLPart('orderBy');
        $last = $orderBy === [] ? [] : $orderBy[\array_key_last($orderBy)]->getParts();
        $expression = $last === [] ? '' : self::squash(self::splitOrderTerm((string) $last[\array_key_last($last)])[0]);
        foreach ($paths as $path) {
            if ($expression === self::squash($path)) {
                return;
            }
        }

        foreach ($paths as $path) {
            $builder->addOrderBy($path, 'ASC');
        }
    }

    /**
     * Replaces `$builder`'s entity selects with `$selects` (result variable => DQL),
     * keeping every scalar it selects, and selects `DISTINCT` rows when a join not marked
     * with {@see ownJoin()} can repeat one and the builder doesn't group its rows.
     *
     * @param array<string, string> $selects
     */
    public function selectScalars(QueryBuilder $builder, array $selects): void
    {
        $entityAliases = $builder->getAllAliases();
        $kept = [];
        /** @var list<Expr\Select> $parts */
        $parts = $builder->getDQLPart('select');
        foreach ($parts as $select) {
            foreach ($select->getParts() as $part) {
                $part = \trim((string) $part);
                $names = \array_map('trim', \explode(',', $part));
                if (\array_diff($names, $entityAliases) === [] || \preg_match('/^partial\s/i', $part) === 1) {
                    continue;
                }
                $kept[] = $part;
            }
        }

        $builder->resetDQLPart('select');
        foreach ($selects as $resultAlias => $dql) {
            $builder->addSelect(\sprintf('%s AS %s', $dql, $resultAlias));
        }
        foreach ($kept as $part) {
            $builder->addSelect($part);
        }

        if ($builder->getDQLPart('groupBy') === [] && $this->repeatsRows($builder)) {
            $builder->distinct();
            $this->selectOrder($builder, [...\array_keys($selects), ...$kept]);
        }
    }

    /**
     * Each row of `$idRows` with its entity at index 0, in order, the entities loaded by
     * the ids under `$idAliases` in queries `$loader` builds. A row whose entity didn't
     * load holds null at index 0.
     *
     * @param list<array<int|string, mixed>> $idRows
     * @param ClassMetadata<object>          $metadata
     * @param array<string, string>          $idAliases identifier field => the result variable holding it
     * @param \Closure(): QueryBuilder       $loader
     *
     * @return list<array<int|string, mixed>>
     */
    public function attach(array $idRows, ClassMetadata $metadata, array $idAliases, \Closure $loader): array
    {
        $keys = [];
        $wanted = [];
        foreach ($idRows as $index => $row) {
            $key = $keys[$index] = $this->rowKey($metadata, $row, $idAliases);
            if ($key !== null) {
                $wanted[$key] ??= \array_map(static fn(string $resultAlias): mixed => $row[$resultAlias] ?? null, $idAliases);
            }
        }

        $loaded = $this->load($wanted, $metadata, $loader);

        $rows = [];
        foreach ($idRows as $index => $row) {
            $key = $keys[$index];
            $rows[] = [0 => $key === null ? null : ($loaded[$key] ?? null)] + $row;
        }

        return $rows;
    }

    /**
     * {@see attach()} over groups of rows in one load, each group's rows kept in order.
     *
     * @template K of array-key
     *
     * @param array<K, list<array<int|string, mixed>>> $groups
     * @param ClassMetadata<object>                    $metadata
     * @param array<string, string>                    $idAliases
     * @param \Closure(): QueryBuilder                 $loader
     *
     * @return array<K, list<array<int|string, mixed>>>
     */
    public function attachGroups(array $groups, ClassMetadata $metadata, array $idAliases, \Closure $loader): array
    {
        $attached = $this->attach(\array_merge(...\array_values($groups)), $metadata, $idAliases, $loader);

        $offset = 0;
        foreach ($groups as $key => $rows) {
            $groups[$key] = \array_slice($attached, $offset, \count($rows));
            $offset += \count($rows);
        }

        return $groups;
    }

    /**
     * The result variable the ids query selects each identifier field of `$metadata`
     * under, by field.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return array<string, string>
     */
    public function idAliases(ClassMetadata $metadata): array
    {
        $aliases = [];
        foreach ($metadata->getIdentifierFieldNames() as $position => $field) {
            $aliases[$field] = self::ID_ALIAS . '_' . $position;
        }

        return $aliases;
    }

    /**
     * Each entity of `$items` once, where it first falls: a null is left out, and so is a
     * repeat an extension's join makes.
     *
     * @param iterable<mixed> $items
     *
     * @return list<object>
     */
    public static function firstOccurrences(iterable $items): array
    {
        $kept = [];
        foreach ($items as $item) {
            if (\is_object($item)) {
                $kept[\spl_object_id($item)] ??= $item;
            }
        }

        return \array_values($kept);
    }

    /**
     * The entities at index 0 of `$rows` grouped by the wire id `$wireIdOf` reads off each
     * row, each once in its group where it first falls. A row with no entity or no wire
     * id is left out.
     *
     * @param iterable<array<int|string, mixed>>           $rows
     * @param \Closure(array<int|string, mixed>): ?string $wireIdOf
     *
     * @return array<string, list<object>>
     */
    public static function firstOccurrencesBy(iterable $rows, \Closure $wireIdOf): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $entity = $row[0] ?? null;
            $wireId = \is_object($entity) ? $wireIdOf($row) : null;
            if ($wireId !== null) {
                \assert(\is_object($entity));
                $groups[$wireId][\spl_object_id($entity)] ??= $entity;
            }
        }

        return \array_map(\array_values(...), $groups);
    }

    /**
     * The entities `$wanted` names, each a map of identifier field to value keyed by
     * {@see rowKey()}, loaded in queries `$loader` builds and keyed the same way.
     *
     * @param array<string, array<string, mixed>> $wanted
     * @param ClassMetadata<object>               $metadata
     * @param \Closure(): QueryBuilder            $loader
     *
     * @return array<string, object>
     */
    private function load(array $wanted, ClassMetadata $metadata, \Closure $loader): array
    {
        $loaded = [];
        foreach (\array_chunk($wanted, self::LOAD_CHUNK, true) as $chunk) {
            $builder = $loader();
            $this->ids->whereIdsAre($builder, $metadata, $builder->getRootAliases()[0] ?? throw new \LogicException('The load query has no root alias.'), \array_values($chunk));

            /** @var list<mixed> $result */
            $result = $builder->getQuery()->getResult();
            foreach ($result as $entity) {
                $entity = \is_array($entity) ? ($entity[0] ?? null) : $entity;
                if (!\is_object($entity)) {
                    continue;
                }
                $key = $this->entityKey($metadata, $entity);
                if ($key !== null) {
                    $loaded[$key] = $entity;
                }
            }
        }

        return $loaded;
    }

    /**
     * A string naming the entity whose id a row holds under `$idAliases`, the same for
     * every form of the id, or null when the row holds none.
     *
     * @param ClassMetadata<object>    $metadata
     * @param array<int|string, mixed> $row
     * @param array<string, string>    $idAliases
     */
    private function rowKey(ClassMetadata $metadata, array $row, array $idAliases): ?string
    {
        if (!$metadata->isIdentifierComposite) {
            return $this->ids->key($metadata, $row[\reset($idAliases)] ?? null);
        }

        $parts = [];
        foreach ($idAliases as $field => $resultAlias) {
            $part = $this->ids->fieldKey($metadata, $field, $row[$resultAlias] ?? null);
            if ($part === null) {
                return null;
            }
            $parts[] = $part;
        }

        return \implode("\0", $parts);
    }

    /**
     * The {@see rowKey()} of a loaded entity.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function entityKey(ClassMetadata $metadata, object $entity): ?string
    {
        $fields = $metadata->getIdentifierFieldNames();
        $values = $metadata->isIdentifierComposite
            ? $metadata->getIdentifierValues($entity)
            : [$fields[0] => $this->ids->valueOf($metadata, $entity)];

        return $this->rowKey($metadata, $values, \array_combine($fields, $fields));
    }

    /**
     * Whether a join of `$builder` not marked with {@see ownJoin()} can give one root row
     * more than once: a join to a to-many association, or an entity joined by a condition
     * of its own, whose rows it can't count, unless that condition can hold for no row.
     */
    private function repeatsRows(QueryBuilder $builder): bool
    {
        /** @var array<string, ClassMetadata<object>> $metadataOf */
        $metadataOf = [];
        /** @var list<Expr\From> $froms */
        $froms = $builder->getDQLPart('from');
        foreach ($froms as $from) {
            $metadataOf[$from->getAlias()] = $this->entityManager->getClassMetadata($from->getFrom());
        }

        /** @var array<string, list<Expr\Join>> $joins */
        $joins = $builder->getDQLPart('join');
        foreach ($joins as $list) {
            foreach ($list as $join) {
                $alias = (string) $join->getAlias();
                $own = isset(self::$ownJoins[$join]);
                $target = $join->getJoin();

                if (\preg_match('/^(\w+)\.(\w+)$/', $target, $match) === 1) {
                    $owner = $metadataOf[$match[1]] ?? null;
                    if ($owner === null || !$owner->hasAssociation($match[2])) {
                        if (!$own) {
                            return true;
                        }

                        continue;
                    }

                    $metadataOf[$alias] = $this->entityManager->getClassMetadata($owner->getAssociationTargetClass($match[2]));
                    if (!$own && $owner->isCollectionValuedAssociation($match[2])) {
                        return true;
                    }

                    continue;
                }

                if (\class_exists($target)) {
                    $metadataOf[$alias] = $this->entityManager->getClassMetadata($target);
                }
                if (!$own && \trim((string) $join->getCondition()) !== '1 = 0') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Selects each `ORDER BY` term of a `DISTINCT` query that isn't already a result
     * variable as a hidden one and orders by that, since the engines refuse to order
     * distinct rows by a value the query doesn't select.
     *
     * @param list<string> $selected the result variables and select parts the query has
     */
    private function selectOrder(QueryBuilder $builder, array $selected): void
    {
        /** @var list<Expr\OrderBy> $orderBy */
        $orderBy = $builder->getDQLPart('orderBy');
        if ($orderBy === []) {
            return;
        }

        $variables = [];
        foreach ($selected as $part) {
            $name = \preg_match('/\sAS\s+(?:HIDDEN\s+)?(\w+)$/i', $part, $match) === 1 ? $match[1] : $part;
            $variables[\strtolower($name)] = true;
        }

        $builder->resetDQLPart('orderBy');
        $count = 0;
        foreach ($orderBy as $order) {
            foreach ($order->getParts() as $part) {
                [$expression, $direction] = self::splitOrderTerm((string) $part);
                if (!isset($variables[\strtolower($expression)])) {
                    $variable = 'jsonapi_order_' . $count++;
                    $builder->addSelect(\sprintf('%s AS HIDDEN %s', $expression, $variable));
                    $expression = $variable;
                }
                $builder->addOrderBy($expression, $direction);
            }
        }
    }

    /**
     * An `ORDER BY` term's expression and its direction, upper-cased, or null when it
     * names none.
     *
     * @return array{string, ?string}
     */
    private static function splitOrderTerm(string $term): array
    {
        \preg_match('/^(.*?)(?:\s+(ASC|DESC))?$/is', \trim($term), $match);

        return [$match[1] ?? '', isset($match[2]) && $match[2] !== '' ? \strtoupper($match[2]) : null];
    }

    /**
     * `$dql` lower-cased without spaces, to compare two spellings of one expression.
     */
    private static function squash(string $dql): string
    {
        return \strtolower(\str_replace(' ', '', $dql));
    }

    /**
     * @return ClassMetadata<object>
     */
    private function rootMetadata(QueryBuilder $builder): ClassMetadata
    {
        return $this->entityManager->getClassMetadata($builder->getRootEntities()[0] ?? throw new \LogicException('The list query has no root entity.'));
    }
}
