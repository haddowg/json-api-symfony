<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;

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
 * deleted between the two queries is left out.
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

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DoctrineIdentifiers $ids,
    ) {}

    /**
     * The entities `$builder` reads, each once, in its order.
     *
     * @param \Closure(): QueryBuilder $loader a fresh builder rooted on the entity, its extensions applied for the load
     *
     * @return list<object>
     */
    public function entities(QueryBuilder $builder, \Closure $loader): array
    {
        $entities = [];
        foreach ($this->rows($builder, $loader, once: true) as $row) {
            $entity = $row[0];
            \assert(\is_object($entity));
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * The rows `$builder` reads, each the entity at index 0 beside the scalars the
     * builder selects, as Doctrine returns a mixed result. With `$once`, a row for an
     * entity an earlier row holds is left out.
     *
     * @param \Closure(): QueryBuilder $loader   a fresh builder rooted on the entity, its extensions applied for the load
     * @param list<string>             $ownJoins the aliases of joins known to give each root row once
     *
     * @return list<array<int|string, mixed>>
     */
    public function rows(QueryBuilder $builder, \Closure $loader, bool $once = false, array $ownJoins = []): array
    {
        $metadata = $this->rootMetadata($builder);
        $aliases = $this->idAliases($metadata);

        /** @var list<array<int|string, mixed>> $idRows */
        $idRows = $this->idsQuery($builder, $ownJoins)->getQuery()->getResult();

        return $this->attach($idRows, $metadata, $aliases, $loader, $once, strip: true);
    }

    /**
     * The first `$limit` rows of `$builder`, which reads up to `$limit + 1`, as
     * {@see rows()} returns them, and whether a further row exists. Both are decided by the
     * ids query, so a row deleted before its load shortens the page without hiding the
     * rows after it.
     *
     * @param \Closure(): QueryBuilder $loader
     * @param list<string>             $ownJoins the aliases of joins known to give each root row once
     *
     * @return array{list<array<int|string, mixed>>, bool}
     */
    public function probe(QueryBuilder $builder, \Closure $loader, int $limit, bool $once = false, bool $keepMissing = false, array $ownJoins = []): array
    {
        $metadata = $this->rootMetadata($builder);

        /** @var list<array<int|string, mixed>> $idRows */
        $idRows = $this->idsQuery($builder, $ownJoins)->getQuery()->getResult();
        $hasMore = \count($idRows) > $limit;

        return [$this->attach(\array_slice($idRows, 0, $limit), $metadata, $this->idAliases($metadata), $loader, $once, strip: true, keepMissing: $keepMissing), $hasMore];
    }

    /**
     * `$builder` as its ids query: the root's id in place of the entity selects, and
     * `DISTINCT` rows when a join other than `$ownJoins` can repeat one.
     *
     * @param list<string> $ownJoins the aliases of joins known to give each root row once
     */
    public function idsQuery(QueryBuilder $builder, array $ownJoins = []): QueryBuilder
    {
        $metadata = $this->rootMetadata($builder);
        $alias = $builder->getRootAliases()[0] ?? throw new \LogicException('The list query has no root alias.');

        $selects = [];
        foreach ($this->idAliases($metadata) as $field => $resultAlias) {
            $selects[$resultAlias] = $metadata->hasAssociation($field) ? \sprintf('IDENTITY(%s.%s)', $alias, $field) : $alias . '.' . $field;
        }

        $ids = clone $builder;
        $this->tiebreakById($ids);
        $this->selectScalars($ids, $selects, $ownJoins);

        return $ids;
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
            $paths[] = $metadata->hasAssociation($field) ? \sprintf('IDENTITY(%s.%s)', $alias, $field) : $alias . '.' . $field;
        }

        /** @var list<Expr\OrderBy> $orderBy */
        $orderBy = $builder->getDQLPart('orderBy');
        $last = $orderBy === [] ? [] : $orderBy[\array_key_last($orderBy)]->getParts();
        $lastTerm = $last === [] ? '' : \trim((string) $last[\array_key_last($last)]);
        $expression = \preg_match('/^(.*?)(?:\s+(?:ASC|DESC))?$/is', $lastTerm, $match) === 1 ? \strtolower(\str_replace(' ', '', $match[1])) : '';
        foreach ($paths as $path) {
            if ($expression === \strtolower(\str_replace(' ', '', $path))) {
                return;
            }
        }

        foreach ($paths as $path) {
            $builder->addOrderBy($path, 'ASC');
        }
    }

    /**
     * Replaces `$builder`'s entity selects with `$selects` (result variable => DQL),
     * keeping every scalar it selects, and selects `DISTINCT` rows when a join other than
     * `$ownJoins` can repeat one and the builder doesn't group its rows.
     *
     * @param array<string, string> $selects
     * @param list<string>          $ownJoins the aliases of joins the caller made and knows the rows of
     */
    public function selectScalars(QueryBuilder $builder, array $selects, array $ownJoins = []): void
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

        if ($builder->getDQLPart('groupBy') === [] && $this->repeatsRows($builder, $ownJoins)) {
            $builder->distinct();
            $this->selectOrder($builder, [...\array_keys($selects), ...$kept]);
        }
    }

    /**
     * Each row of `$idRows` with its entity at index 0, in order, the entities loaded by
     * the ids under `$idAliases` in queries `$loader` builds. A row whose entity didn't
     * load is left out, or with `$keepMissing` kept with null at index 0, and with `$once`
     * a row for an entity an earlier row holds is left out. With `$strip` the id columns
     * are dropped from the rows.
     *
     * @param list<array<int|string, mixed>> $idRows
     * @param ClassMetadata<object>          $metadata
     * @param array<string, string>          $idAliases identifier field => the result variable holding it
     * @param \Closure(): QueryBuilder       $loader
     *
     * @return list<array<int|string, mixed>>
     */
    public function attach(array $idRows, ClassMetadata $metadata, array $idAliases, \Closure $loader, bool $once = false, bool $strip = false, bool $keepMissing = false): array
    {
        $loaded = $this->load($idRows, $metadata, $idAliases, $loader);

        $rows = [];
        $seen = [];
        foreach ($idRows as $row) {
            $key = $this->rowKey($metadata, $row, $idAliases);
            $entity = $key === null ? null : ($loaded[$key] ?? null);
            if (($entity === null && !$keepMissing) || ($once && $key !== null && isset($seen[$key]))) {
                continue;
            }
            if ($key !== null) {
                $seen[$key] = true;
            }

            if ($strip) {
                foreach ($idAliases as $resultAlias) {
                    unset($row[$resultAlias]);
                }
            }
            $rows[] = [0 => $entity] + $row;
        }

        return $rows;
    }

    /**
     * The entities whose ids `$idRows` hold under `$idAliases`, loaded in queries
     * `$loader` builds, keyed by {@see rowKey()}.
     *
     * @param list<array<int|string, mixed>> $idRows
     * @param ClassMetadata<object>          $metadata
     * @param array<string, string>          $idAliases
     * @param \Closure(): QueryBuilder       $loader
     *
     * @return array<string, object>
     */
    public function load(array $idRows, ClassMetadata $metadata, array $idAliases, \Closure $loader): array
    {
        $wanted = [];
        foreach ($idRows as $row) {
            $key = $this->rowKey($metadata, $row, $idAliases);
            if ($key !== null) {
                $wanted[$key] ??= \array_map(static fn(string $resultAlias): mixed => $row[$resultAlias] ?? null, $idAliases);
            }
        }

        $loaded = [];
        foreach (\array_chunk($wanted, self::LOAD_CHUNK, true) as $chunk) {
            $builder = $loader();
            $this->whereIdsAre($builder, $metadata, \array_values($chunk));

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
     * Narrows `$builder`'s root to the ids `$values` give, each a list of identifier field
     * values in `$metadata`'s order: `IN (…)` over a single id, OR'd tuples over a
     * composite one.
     *
     * @param ClassMetadata<object> $metadata
     * @param list<array<string, mixed>> $values
     */
    private function whereIdsAre(QueryBuilder $builder, ClassMetadata $metadata, array $values): void
    {
        $alias = $builder->getRootAliases()[0] ?? throw new \LogicException('The load query has no root alias.');

        if (!$metadata->isIdentifierComposite) {
            $builder->andWhere(DoctrineIdentifiers::path($metadata, $alias) . ' IN (:jsonapi_load_ids)');
            $this->ids->bindList($builder, 'jsonapi_load_ids', $metadata, \array_map(static fn(array $id): mixed => \reset($id), $values));

            return;
        }

        $conditions = [];
        foreach ($values as $index => $id) {
            $parts = [];
            foreach ($id as $field => $value) {
                $name = \sprintf('jsonapi_load_%d_%s', $index, $field);
                $path = $metadata->hasAssociation($field) ? \sprintf('IDENTITY(%s.%s)', $alias, $field) : $alias . '.' . $field;
                $parts[] = \sprintf('%s = :%s', $path, $name);
                $type = $this->ids->fieldType($metadata, $field);
                $database = $this->ids->fieldToDatabase($metadata, $field, $value);
                $type === null
                    ? $builder->setParameter($name, $database)
                    : $builder->setParameter($name, $database, $type->getBindingType());
            }
            $conditions[] = '(' . \implode(' AND ', $parts) . ')';
        }
        $builder->andWhere(\implode(' OR ', $conditions));
    }

    /**
     * A string naming the entity whose id a row holds under `$idAliases`, the same for
     * every form of the id, or null when the row holds none.
     *
     * @param ClassMetadata<object>      $metadata
     * @param array<int|string, mixed>   $row
     * @param array<string, string>      $idAliases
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
        if (!$metadata->isIdentifierComposite) {
            return $this->ids->key($metadata, $this->ids->valueOf($metadata, $entity));
        }

        $parts = [];
        $values = $metadata->getIdentifierValues($entity);
        foreach ($metadata->getIdentifierFieldNames() as $field) {
            $part = $this->ids->fieldKey($metadata, $field, $values[$field] ?? null);
            if ($part === null) {
                return null;
            }
            $parts[] = $part;
        }

        return \implode("\0", $parts);
    }

    /**
     * Whether a join of `$builder` other than `$ownJoins` can give one root row more than
     * once: a join to a to-many association, or an entity joined by a condition of its
     * own, whose rows it can't count, unless that condition can hold for no row.
     *
     * @param list<string> $ownJoins
     */
    private function repeatsRows(QueryBuilder $builder, array $ownJoins): bool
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
                $own = \in_array($alias, $ownJoins, true);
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
                \preg_match('/^(.*?)(?:\s+(ASC|DESC))?$/is', \trim((string) $part), $match);
                $expression = $match[1] ?? '';
                $direction = isset($match[2]) && $match[2] !== '' ? \strtoupper($match[2]) : null;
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
     * @return ClassMetadata<object>
     */
    private function rootMetadata(QueryBuilder $builder): ClassMetadata
    {
        return $this->entityManager->getClassMetadata($builder->getRootEntities()[0] ?? throw new \LogicException('The list query has no root entity.'));
    }
}
