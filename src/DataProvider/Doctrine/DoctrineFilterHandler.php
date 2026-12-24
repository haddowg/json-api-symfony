<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\GuidType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Resource\Filter\DateRange;
use haddowg\JsonApi\Resource\Filter\FilterHandlerInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\MorphTarget;
use haddowg\JsonApi\Resource\Filter\Range;
use haddowg\JsonApi\Resource\Filter\RelationHop;
use haddowg\JsonApi\Resource\Filter\ThroughPath;
use haddowg\JsonApi\Resource\Filter\UnsupportedFilter;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereAll;
use haddowg\JsonApi\Resource\Filter\WhereAny;
use haddowg\JsonApi\Resource\Filter\WhereColumn;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIdNotIn;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Resource\Filter\WhereMatches;
use haddowg\JsonApi\Resource\Filter\WhereMorph;
use haddowg\JsonApi\Resource\Filter\WhereNotIn;
use haddowg\JsonApi\Resource\Filter\WhereNotNull;
use haddowg\JsonApi\Resource\Filter\WhereNull;
use haddowg\JsonApi\Resource\Filter\WhereSet;
use haddowg\JsonApi\Resource\Filter\WhereSetMatch;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Filter\WhereThroughIn;
use haddowg\JsonApi\Resource\Through\FiltersThrough;
use haddowg\JsonApi\Resource\Through\RelationPath;
use haddowg\JsonApiBundle\DataProvider\Doctrine\Filter\WhereHasMatching;
use haddowg\JsonApiBundle\DataProvider\FilterPaths;
use haddowg\JsonApiBundle\DataProvider\ReadsFilterPathsInterface;

/**
 * Executes core's filter value objects against a Doctrine `QueryBuilder`,
 * pushing each predicate down to DQL (`andWhere`, parameter-bound). Semantics
 * mirror core's in-memory `ArrayFilterHandler` — the conformance witness — so
 * the same spec test passes on both providers:
 *
 * - {@see Where} comparison operators map to their DQL equivalents; `like`,
 *   `starts` and `ends` are the three wildcard-`LIKE` string strategies — all
 *   **case-insensitive for ASCII** (the reference contract — the in-memory handler
 *   folds via `stripos`/`str_ends_with`): the value is wildcard-escaped and both
 *   sides are `LOWER()`ed so the behaviour does not depend on the platform's `LIKE`
 *   collation (PostgreSQL's `LIKE` is case-sensitive, SQLite's folds ASCII only).
 *   They differ only in where the `%` wildcard wraps the value — contains `%…%`,
 *   starts `…%`, ends `%…` (the `Contains`/`StartsWith`/`EndsWith` conveniences).
 *   Case-folding beyond ASCII remains platform-defined. `==`/`===` both map to `=`
 *   — DQL has a single, type-coercing equality.
 * - {@see Range} (and {@see \haddowg\JsonApi\Resource\Filter\DateRange}, which
 *   extends it) is the structured `min`/`max` filter: two push-down `andWhere`
 *   predicates (`>= min`, `<= max`) over the present bounds on the SAME primary
 *   query — one query, no join, no subquery, no relation load.
 * - {@see WhereIn}/{@see WhereIdIn} with an empty value list match nothing
 *   (`IN ()` is not valid SQL); the negated variants then match everything.
 * - {@see WhereNull}/{@see WhereNotNull} ignore the request value entirely.
 * - {@see WhereAll}/{@see WhereAny} are server-composed boolean groups: each child
 *   is applied through this same dispatch (fanning the group's value uniformly),
 *   its predicate captured, and the children recombined with `andX()`/`orX()` as
 *   one composite `andWhere` — so a fanning group is a multi-column search and a
 *   fixed-child group a canned toggle, and groups nest (a group child re-enters
 *   here). A `->fixed()` `Where` needs no arm of its own: its pinned value rides
 *   the existing `deserialize` seam, so the {@see Where} arm runs it unchanged.
 * - {@see WhereMatches} is a boolean toggle over its children: `true` ANDs their
 *   captured predicates, `false` keeps every other row as
 *   `CASE WHEN (<children>) THEN 1 ELSE 0 END = 0`, so a row whose condition SQL can't
 *   decide (a null under a comparison) falls under `false` and the two values together
 *   are always the whole collection. Only a child's `WHERE` is negated, never a join it
 *   adds, so a custom child keeps its joins `LEFT` or moves them into an `EXISTS`.
 * - {@see WhereColumn} compares two columns of the row. With `through()` its second
 *   column is read on the row a path of to-one relations reaches, in the same scoped
 *   correlated `EXISTS` a traversal builds, the leaf comparing the reached column
 *   with the outer row's.
 * - {@see WhereHas}/{@see WhereDoesntHave}, {@see WhereThrough} and the bundle's
 *   {@see WhereHasMatching} are relationship filters: each matches rows whose
 *   named relationship has at least one related row (optionally narrowed). All
 *   three share ONE correlated `EXISTS` (or `NOT EXISTS`) subquery builder
 *   ({@see existsSubquery()}) — set-membership, not a join into the primary
 *   `SELECT`, so the primary-data rows are neither duplicated nor in need of a
 *   `DISTINCT`, and a to-one and a to-many translate identically; it never
 *   hydrates the relation, so linkage / `?include` / the relationQuery profile
 *   compose for free. The subquery roots on the RELATED entity (the first hop's
 *   target) and correlates back to the outer owner, so an inner predicate hangs
 *   off the related root. The three front-ends differ only in what they ask of
 *   that builder:
 *   - {@see WhereHas}/{@see WhereDoesntHave} — the degenerate length-1 path: no
 *     further hops, no leaf predicate, pure existence (the in-memory handler's
 *     non-empty-collection / non-null witness; negated for `WhereDoesntHave`).
 *   - {@see WhereThrough} — a dotted traversal: the intermediate segments chain
 *     as joins off the related root and the final segment compares as the leaf,
 *     `EXISTS-ANY` (the portable, value-validated default).
 *   - {@see WhereThroughIn} — the same traversal with an `IN` over the requested
 *     list at the leaf, still one `EXISTS` however many values are requested; an
 *     empty list matches nothing. For either traversal, a path resolved to end on a
 *     relationship joins every segment and compares the identifier of the entity
 *     the last hop reached.
 *   - {@see WhereHasMatching} — a single relationship hop whose related root is
 *     narrowed by an author-supplied {@see \Doctrine\Common\Collections\Criteria}
 *     (via `addCriteria`) or a raw-subquery closure (the Doctrine-only escape
 *     hatch; not value-validated, not portable).
 *
 * Columns come from the server-side resource declaration, never the client, and
 * are validated as DQL field paths (dots allowed for embeddables) before being
 * interpolated; values are always bound as query parameters.
 *
 * The handler is also the bundle's {@see AliasAwareFilterHandler}: the shared
 * {@see \haddowg\JsonApiBundle\DataProvider\CriteriaApplier} can push a declared
 * filter down onto a NON-root alias of the query (the pivot related-collection path
 * applies pivot keys on the joined `pivot` alias, related keys on the root, all on
 * the one builder). `apply()` is `applyOn()` on the query root, so
 * every non-pivot path stays byte-identical.
 *
 * A custom {@see FilterInterface} the built-ins do not recognise is delegated to a
 * registered {@see DoctrineFilterArmInterface} (constructor-injected from the
 * autoconfigured tag, first {@see DoctrineFilterArmInterface::supports()} match wins)
 * before {@see UnsupportedFilter} is raised — the Doctrine half of the framework's
 * extensible-handler seam.
 *
 * @implements FilterHandlerInterface<QueryBuilder>
 * @implements AliasAwareFilterHandler<QueryBuilder>
 */
final class DoctrineFilterHandler implements FilterHandlerInterface, AliasAwareFilterHandler, ReadsFilterPathsInterface
{
    /**
     * Data-layer-specific remediation appended to the core {@see UnsupportedFilter}
     * message when a custom filter reaches this Doctrine handler with no arm to run it —
     * naming the seam that would handle it, so the 500's message points at the fix.
     */
    /**
     * Doctrine types of an integer column a stored morph id or a target id may be kept in.
     */
    private const array INTEGER_ID_TYPES = ['integer', 'bigint', 'smallint'];

    /**
     * Doctrine types of a text column a stored morph id may be kept in.
     */
    private const array TEXT_ID_TYPES = ['string', 'ascii_string', 'text'];

    private const string COMPARE_AS_STORED = 'stored';

    private const string COMPARE_AS_UUID_TEXT = 'uuid_text';

    /**
     * How many admitted morph ids bind in one `IN` list. The lists of one filter share a
     * statement, so its parameter limit, 32766 on SQLite by default and 65535 on MySQL and
     * PostgreSQL, bounds their total.
     */
    private static int $morphIdChunk = 2000;

    private const string ARM_HINT = 'To run a custom filter on the Doctrine provider, register a DoctrineFilterArmInterface (tag: json_api.doctrine_filter_arm) — see the "custom filters and sorts: the arm seam" section of the doctrine docs.';

    /**
     * @var list<DoctrineFilterArmInterface>
     */
    private readonly array $arms;

    private readonly NaiveDateTimeStorage $dates;

    private int $subqueries = 0;

    /**
     * The key of the filter being applied at the top, while it is.
     */
    private ?string $sentKey = null;

    /**
     * Whether the filter being applied is the leaf of a `->through()` path, whose ids
     * core has decoded through the reached type's encoder already.
     */
    private bool $decodedLeaf = false;

    /**
     * The stem of the next parameter placeholder, distinct inside a `->through()` leaf so
     * the leaf's parameters can move onto the outer query.
     */
    private string $placeholderStem = 'jsonapi_filter_';

    /**
     * The alias, declared column and mapped field of a `->through()` leaf comparing the
     * reached type's id, while that leaf is applied.
     *
     * @var array{string, string, string}|null
     */
    private ?array $idLeaf = null;

    /**
     * The declared relations of the type the filter being applied runs against, from
     * {@see withPaths()}.
     */
    private ?FilterPaths $paths = null;

    /**
     * @param iterable<DoctrineFilterArmInterface>                                   $arms             author arms for custom filter types, consulted in order
     * @param (\Closure(BelongsToMany, class-string): ?PivotAssociation)|null $pivotAssociation the association entity behind a pivot `belongsToMany` declared on an entity class, or null when the relation's related type has no entity
     * @param (\Closure(class-string, list<string>): ?IdEncoderInterface)|null $encoderFor   the id encoder that decodes a wire id compared with the entity class's id, given the types the filter names
     * @param (\Closure(string): list<DoctrineExtensionInterface>)|null        $extensionsFor the query extensions that scope a type's rows, applied to every relation a path reaches through
     * @param (\Closure(string): ?class-string)|null                            $entityClassFor the entity class serving a type, whose query extensions scope the targets a WhereMorph of that type matches
     * @param (\Closure(RelationInterface, string, list<string>): ?list<mixed>)|null $storedKeys the keys a morph relation stores for the decoded ids a WhereMorph selects of a type whose Id reads an alternate key, or null when it stores those ids
     * @param (\Closure(RelationInterface, string, \Closure(): list<mixed>, ?\haddowg\JsonApi\Request\JsonApiRequestInterface): ?list<mixed>)|null $admitStored the stored keys among those given whose targets of a type with an alternate key its scope admits, or null when the type has none
     * @param (\Closure(string): array{?string, ?IdEncoderInterface})|null     $keyOf        the field holding a type's alternate key, or null when it has none, and its id encoder, which join an inverse relation's link rows to a row of that type
     */
    public function __construct(
        iterable $arms = [],
        private readonly ?\Closure $pivotAssociation = null,
        private readonly ?\Closure $encoderFor = null,
        private readonly ?\Closure $extensionsFor = null,
        private readonly ?\Closure $entityClassFor = null,
        private readonly ?\Closure $storedKeys = null,
        private readonly ?\Closure $admitStored = null,
        private readonly ?object $provider = null,
        private readonly ?\Closure $keyOf = null,
    ) {
        $this->arms = \is_array($arms) ? \array_values($arms) : \iterator_to_array($arms, false);
        $this->dates = new NaiveDateTimeStorage();
    }

    public function withPaths(FilterPaths $paths, \Closure $apply): mixed
    {
        $previous = $this->paths;
        $this->paths = $paths;
        try {
            return $apply();
        } finally {
            $this->paths = $previous;
        }
    }

    public function apply(FilterInterface $filter, mixed $query, mixed $value): mixed
    {
        if (!$query instanceof QueryBuilder) {
            throw new \LogicException(\sprintf(
                'The %s expects a %s query; got %s.',
                self::class,
                QueryBuilder::class,
                \get_debug_type($query),
            ));
        }

        return $this->applyOn($filter, $query, $value, $this->rootAlias($query));
    }

    public function applyOn(FilterInterface $filter, mixed $query, mixed $value, string $alias): mixed
    {
        if (!$query instanceof QueryBuilder) {
            throw new \LogicException(\sprintf(
                'The %s expects a %s query; got %s.',
                self::class,
                QueryBuilder::class,
                \get_debug_type($query),
            ));
        }

        // A refusal of a group's child names the key the client sent: the outermost one.
        if ($this->sentKey === null) {
            $this->sentKey = $filter->key();
            try {
                return $this->applyOn($filter, $query, $value, $alias);
            } finally {
                $this->sentKey = null;
            }
        }

        if ($filter instanceof FiltersThrough && $filter->throughRelations() !== null) {
            return $this->through($query, $filter, $value, $alias);
        }

        return match (true) {
            // Server-composed boolean groups: recurse each child into a captured
            // predicate and combine with andX()/orX() as one composite andWhere.
            $filter instanceof WhereMatches => $this->whereMatches($query, $filter, $value, $alias),
            $filter instanceof WhereColumn => $this->whereColumn($query, $filter, $alias),
            $filter instanceof WhereAll => $this->whereAll($query, $filter, $value, $alias),
            $filter instanceof WhereAny => $this->whereAny($query, $filter, $value, $alias),
            $filter instanceof Where => $this->where($filter, $query, $value, $alias),
            $filter instanceof WhereIn => $this->whereIn($query, $this->pivotColumn($filter->column, $alias), $this->members($filter, $value), false, $alias),
            $filter instanceof WhereNotIn => $this->whereIn($query, $this->pivotColumn($filter->column, $alias), $this->members($filter, $value), true, $alias),
            $filter instanceof WhereIdIn => $this->whereIn($query, $this->idColumn($query, $filter->column, $alias), $this->storageIds($query, $alias, $this->members($filter, $value)), false, $alias),
            $filter instanceof WhereIdNotIn => $this->whereIn($query, $this->idColumn($query, $filter->column, $alias), $this->storageIds($query, $alias, $this->members($filter, $value)), true, $alias),
            $filter instanceof WhereNull => $query->andWhere(\sprintf('%s IS NULL', $this->path($this->pivotColumn($filter->column, $alias), $alias))),
            $filter instanceof WhereNotNull => $query->andWhere(\sprintf('%s IS NOT NULL', $this->path($this->pivotColumn($filter->column, $alias), $alias))),
            $filter instanceof WhereSet => $this->whereSet($query, $filter, $value, $alias),
            $filter instanceof WhereMorph => $this->whereMorph($query, $filter, $value, $alias),
            $filter instanceof WhereThrough => $this->whereThrough($query, $filter, $value, $alias),
            $filter instanceof WhereThroughIn => $this->whereThroughIn($query, $filter, $value, $alias),
            $filter instanceof WhereHas => $this->whereHas($query, $this->pivotColumn($filter->relationship, $alias), false, $alias),
            $filter instanceof WhereDoesntHave => $this->whereHas($query, $this->pivotColumn($filter->relationship, $alias), true, $alias),
            $filter instanceof WhereHasMatching => $this->whereHasMatching($query, $filter, $value, $alias),
            // Range (and DateRange, which extends it) is a structured min/max filter:
            // two push-down andWhere predicates on the SAME builder, no subquery.
            $filter instanceof Range => $this->range($query, $filter, $value, $alias),
            // A self-applying filter carries its own Doctrine query fragment (a named
            // query-builder method, a Criteria, raw DQL) — consulted before the arm
            // registry, so no separate arm service is needed.
            $filter instanceof AppliesToQueryBuilder => $this->applySelf($filter, $query, $value, $alias),
            default => $this->applyArm($filter, $query, $value, $alias),
        };
    }

    /**
     * Runs a self-applying filter's own Doctrine query fragment, returning the builder so
     * it composes in the match exactly like a built-in. The filter owns its parameter
     * binding (the same discipline an arm follows).
     */
    private function applySelf(AppliesToQueryBuilder $filter, QueryBuilder $query, mixed $value, string $alias): QueryBuilder
    {
        $filter->applyToQueryBuilder($query, $value, $alias);

        return $query;
    }

    /**
     * Delegates a custom {@see FilterInterface} to the first registered
     * {@see DoctrineFilterArmInterface} that {@see DoctrineFilterArmInterface::supports()}
     * it; {@see UnsupportedFilter} when none does (the same signal the built-in
     * default arm gave).
     */
    private function applyArm(FilterInterface $filter, QueryBuilder $query, mixed $value, string $alias): QueryBuilder
    {
        foreach ($this->arms as $arm) {
            if ($arm->supports($filter)) {
                $arm->apply($filter, $query, $value, $alias);

                return $query;
            }
        }

        throw new UnsupportedFilter($filter, self::ARM_HINT);
    }

    /**
     * Relationship-existence predicate ({@see WhereHas}/{@see WhereDoesntHave}):
     * the degenerate front-end of {@see existsSubquery()} — a length-1 path (the
     * relationship is the leaf hop) with NO leaf predicate, so a row matches iff
     * it has at least one related row (negated for `WhereDoesntHave`).
     */
    private function whereHas(QueryBuilder $query, string $relationship, bool $negate, string $alias): QueryBuilder
    {
        $reaches = $this->reaches($query, [[$relationship, $this->relationsFrom($alias, [$relationship])[0] ?? null, false]], null, $alias);

        return $query->andWhere($negate ? \sprintf('NOT (%s)', $reaches) : $reaches);
    }

    /**
     * Dotted-path traversal predicate ({@see WhereThrough}): an `EXISTS-ANY`
     * semi-join — chain the path's intermediate relationship segments as joins
     * inside one subquery and compare the final attribute segment as the leaf,
     * with the same operator vocabulary / `like` semantics as {@see where()}
     * (the shared {@see applyComparison()}). The leaf parameter binds on the
     * OUTER `$query` (which executes), the predicate is added on the leaf alias.
     * A path resolved to a relationship leaf compares the related entity's id with
     * the decoded storage key, bound through the id's Doctrine type.
     */
    private function whereSet(QueryBuilder $query, WhereSet $filter, mixed $value, string $alias): QueryBuilder
    {
        $path = $this->path($this->pivotColumn($filter->column, $alias), $alias);

        return match ($filter->match($value)) {
            WhereSetMatch::Set => $query->andWhere(\sprintf('%s IS NOT NULL', $path)),
            WhereSetMatch::NotSet => $query->andWhere(\sprintf('%s IS NULL', $path)),
            WhereSetMatch::Either => $query,
            WhereSetMatch::Neither => $query->andWhere('1 = 0'),
        };
    }

    /**
     * A {@see WhereMorph} compares the fields a relation declares for its stored
     * identifier: a `MorphTo`'s `identifiedByColumns()` on the row itself, and a
     * `MorphToMany`'s `identifiedByRows()` as one correlated `EXISTS` over its link rows.
     * A stored id may hold the target's storage key or its wire id, so requested ids match
     * either. Warm-up refuses a relation declaring neither, so the throw here is a backstop.
     */
    private function whereMorph(QueryBuilder $query, WhereMorph $filter, mixed $value, string $alias): QueryBuilder
    {
        $selection = $filter->selection($value);
        $target = $filter->resolvedTarget();
        $relation = $target?->relation;
        $forms = $selection->ids !== null && $target !== null ? $target->storedForms($selection->type, $selection->ids) : $selection->ids;
        // A pair holding a primary key compares the keys of the rows the wire ids name.
        $translated = $selection->ids !== null && $relation !== null && $this->storedKeys !== null
            ? ($this->storedKeys)($relation, $selection->type, \array_values(\array_map(static fn(mixed $id): string => \is_scalar($id) || $id instanceof \Stringable ? (string) $id : '', $selection->ids)))
            : null;
        if ($translated !== null) {
            $forms = $translated;
        }

        if ($relation instanceof MorphTo && ($columns = $relation->identifierColumns()) !== null) {
            $stored = $columns->storedValues($selection->type);
            $this->morphPredicate($query, $query, $alias, $columns->type, $stored, $columns->id, $forms);

            return $this->scopeMorph($query, $query, $alias, $columns->type, $stored, $columns->id, $relation, $target, $selection->type, $forms);
        }

        if ($relation instanceof MorphToMany && ($rows = $relation->linkRowFields()) !== null) {
            if (!\class_exists($rows->through)) {
                throw new \LogicException(\sprintf('MorphToMany relation "%s" names the link-row class "%s" with through(), which does not exist.', $relation->name(), $rows->through));
            }
            $rowAlias = 'jsonapi_morph_' . ++$this->subqueries;
            $sub = $query->getEntityManager()->createQueryBuilder()
                ->select('1')
                ->from($rows->through, $rowAlias)
                ->where(\sprintf('%s.%s = %s', $rowAlias, $rows->owner, $alias));
            $stored = $rows->storedValues($selection->type);
            $this->morphPredicate($query, $sub, $rowAlias, $rows->type, $stored, $rows->id, $forms);
            $this->scopeMorph($query, $sub, $rowAlias, $rows->type, $stored, $rows->id, $relation, $target, $selection->type, $forms);

            return $query->andWhere($query->expr()->exists($sub->getDQL()));
        }

        throw new \LogicException(\sprintf(
            'WhereMorph filter "%s" compares the relation "%s", which declares no fields the Doctrine provider can query. Declare the MorphTo with identifiedByColumns(), or the MorphToMany with identifiedByRows().',
            $filter->key,
            $filter->relation,
        ));
    }

    /**
     * Keeps the targets of `$type` a WhereMorph matches, by the id `$alias` stores under
     * `$idField`, to those the type's query extensions admit, as its endpoints' reads do,
     * so a target the scope hides never matches. Through a relation the caller may not
     * read it matches none. A type served by no entity this provider knows, or scoped by
     * no extension, is compared as stored.
     *
     * The stored ids are admitted as a related read admits them, through the type's id
     * encoder and its id's Doctrine type: the requested ids when the request names some,
     * otherwise the distinct ids of that type the column holds. Only a type whose id the
     * column can hold exactly as its table does, with no encoder, is compared with a
     * subquery of the admitted ids instead.
     *
     * @param list<string>     $storedTypes
     * @param list<mixed>|null $forms the requested ids in both stored forms, `null` when the request names none
     */
    private function scopeMorph(QueryBuilder $query, QueryBuilder $predicateOn, string $alias, string $typeField, array $storedTypes, string $idField, RelationInterface $relation, ?MorphTarget $target, string $type, ?array $forms): QueryBuilder
    {
        $paths = $this->paths;
        if ($paths === null) {
            return $predicateOn;
        }
        if ($paths->refuses($relation)) {
            return $predicateOn->andWhere('1 = 0');
        }

        // A type another provider serves decides which of its rows exist, which no query
        // here can apply, so its stored keys are admitted through that provider.
        if ($paths->scopesMorphTargets($relation, $type, $this->provider)) {
            $keys = \array_map(static fn(mixed $key): mixed => $key instanceof \Stringable ? (string) $key : $key, $forms ?? $this->storedMorphIds($predicateOn, $alias, $typeField, $storedTypes, $idField));

            return $this->storedIdIn($query, $predicateOn, $alias, $idField, $this->comparableIds($query, $this->metadataOfAlias($predicateOn, $alias), $idField, StoredIdForms::forms(null, $paths->admitMorphTargets($relation, $type, \array_values($keys)))));
        }

        $extensions = $this->extensionsFor !== null ? ($this->extensionsFor)($type) : [];
        $class = $this->entityClassFor !== null ? ($this->entityClassFor)($type) : null;
        if ($extensions === [] || $class === null) {
            return $predicateOn;
        }

        // A type whose Id reads an alternate key admits the stored keys by its own lookup,
        // whichever key the pairs hold.
        if ($this->admitStored !== null) {
            $keys = fn(): array => \array_values(\array_map(static fn(mixed $key): mixed => $key instanceof \Stringable ? (string) $key : $key, $forms ?? $this->storedMorphIds($predicateOn, $alias, $typeField, $storedTypes, $idField)));
            $admitted = ($this->admitStored)($relation, $type, $keys, $paths->request());
            if ($admitted !== null) {
                return $this->storedIdIn($query, $predicateOn, $alias, $idField, $this->comparableIds($query, $this->metadataOfAlias($predicateOn, $alias), $idField, StoredIdForms::forms(null, $admitted)));
            }
        }

        $metadata = $query->getEntityManager()->getClassMetadata($class);
        $owner = $this->metadataOfAlias($predicateOn, $alias);
        $comparison = $forms === null ? $this->sqlComparison($query, $owner, $idField, $metadata, $target, $type) : null;
        if ($comparison !== null || !$paths->admitsMorphTargets()) {
            // The column is compared as it is, so an index on it serves the query. A uuid read as
            // text, or a guid kept as text, is matched in lower and in upper case on the
            // target's side, since the column may keep it either way.
            $functions = [null];
            if ($comparison === self::COMPARE_AS_UUID_TEXT) {
                $configuration = $query->getEntityManager()->getConfiguration();
                if ($configuration->getCustomStringFunction(UuidText::FUNCTION) === null) {
                    $configuration->addCustomStringFunction(UuidText::FUNCTION, UuidTextFunction::class);
                }
                $functions = [UuidText::FUNCTION, 'UPPER(' . UuidText::FUNCTION . '(%s))'];
            } elseif ($comparison === self::COMPARE_AS_STORED && !$metadata->isIdentifierComposite && $metadata->getTypeOfField($metadata->getSingleIdentifierFieldName()) === 'guid') {
                $functions = ['LOWER', 'UPPER'];
            }
            $stored = $this->path($idField, $alias);
            $predicates = [];
            foreach ($functions as $function) {
                $admitted = ExtensionScope::admitted($query, 'jsonapi_morph_scope_' . ++$this->subqueries, $metadata, $type, $extensions, $paths->request(), $function);
                if ($admitted === null) {
                    return $predicateOn;
                }
                $predicates[] = \sprintf('%s IN (%s)', $stored, $admitted);
            }

            return $predicateOn->andWhere(\count($predicates) === 1 ? $predicates[0] : $query->expr()->orX(...$predicates));
        }

        // A decoded key held as a value object, such as a Uuid, is admitted by its string form.
        $keys = \array_map(static fn(mixed $key): mixed => $key instanceof \Stringable ? (string) $key : $key, $forms ?? $this->storedMorphIds($predicateOn, $alias, $typeField, $storedTypes, $idField));
        // An admitted uuid-like id is bound in both cases, since a text column may keep either.
        $admitted = $this->comparableIds($query, $owner, $idField, StoredIdForms::forms(null, $paths->admitMorphTargets($relation, $type, $keys)));

        return $this->storedIdIn($query, $predicateOn, $alias, $idField, $admitted);
    }

    /**
     * Keeps the rows `$alias` names whose stored id under `$idField` is one of
     * `$admitted`, or none when there are none.
     *
     * @param list<mixed> $admitted
     */
    private function storedIdIn(QueryBuilder $query, QueryBuilder $predicateOn, string $alias, string $idField, array $admitted): QueryBuilder
    {
        $owner = $this->metadataOfAlias($predicateOn, $alias);
        if ($admitted === []) {
            return $predicateOn->andWhere('1 = 0');
        }

        // The lists share one statement, so its parameter limit still bounds them all together.
        $path = $this->path($idField, $alias);
        $chunks = [];
        foreach (\array_chunk($admitted, \max(1, self::$morphIdChunk)) as $chunk) {
            $placeholder = $this->placeholder($query);
            $query->setParameter($placeholder, ...$this->listParameter($query, $owner, $idField, $chunk));
            $chunks[] = \sprintf('%s IN (:%s)', $path, $placeholder);
        }

        return $predicateOn->andWhere(\count($chunks) === 1 ? $chunks[0] : $query->expr()->orX(...$chunks));
    }

    /**
     * Sets how many admitted ids bind in one `IN` list, for a test to force several.
     *
     * @internal
     */
    public static function chunkMorphIdsBy(int $size): void
    {
        self::$morphIdChunk = \max(1, $size);
    }

    /**
     * How a stored morph id compares with the targets of `$type` in one SQL statement, or
     * null when it can't, so the stored ids are admitted and bound instead. It needs a
     * single id and no id encoder, so the storage key and the wire id are the same value.
     * A morph column and a target id column of one family, both integers or both text,
     * compare as they are. A text column against a uuid id compares with the id read as
     * its canonical text where {@see UuidText} can write that. Any other pair, such as text
     * against an integer, which PostgreSQL has no comparison for, can't.
     *
     * @param ClassMetadata<object>|null $owner  the entity holding the morph id
     * @param ClassMetadata<object>      $target the entity serving `$type`
     */
    private function sqlComparison(QueryBuilder $query, ?ClassMetadata $owner, string $idField, ClassMetadata $target, ?MorphTarget $morphTarget, string $type): ?string
    {
        if ($target->isIdentifierComposite) {
            return self::COMPARE_AS_STORED;
        }
        if (($morphTarget?->ids[$type] ?? null)?->encoder() !== null || $owner === null || !$owner->hasField($idField)) {
            return null;
        }

        $family = static fn(?string $type): ?string => match (true) {
            \in_array($type, self::INTEGER_ID_TYPES, true) => 'integer',
            \in_array($type, self::TEXT_ID_TYPES, true) => 'text',
            default => null,
        };
        $stored = $family($owner->getTypeOfField($idField));
        $idType = $target->getTypeOfField($target->getSingleIdentifierFieldName());
        $platform = $query->getEntityManager()->getConnection()->getDatabasePlatform();

        return match (true) {
            $stored === 'text' && UuidText::supports($platform, $idType) => self::COMPARE_AS_UUID_TEXT,
            // A guid is text where the platform has no native uuid column.
            $stored !== null && $stored === ($idType === 'guid' ? 'text' : $family($idType)) => self::COMPARE_AS_STORED,
            default => null,
        };
    }

    /**
     * The distinct ids of a type among `$storedTypes` the rows `$alias` names hold under
     * `$idField`, unscoped: the targets a type-only WhereMorph can reach.
     *
     * @param list<string> $storedTypes
     *
     * @return list<string|int>
     */
    private function storedMorphIds(QueryBuilder $predicateOn, string $alias, string $typeField, array $storedTypes, string $idField): array
    {
        $metadata = $this->metadataOfAlias($predicateOn, $alias);
        if ($metadata === null || $storedTypes === []) {
            return [];
        }

        $rows = $predicateOn->getEntityManager()->createQueryBuilder()
            ->select(\sprintf('DISTINCT jsonapi_morph_ids.%s AS id', $idField))
            ->from($metadata->getName(), 'jsonapi_morph_ids')
            ->where(\sprintf('jsonapi_morph_ids.%s IN (:jsonapi_morph_types)', $typeField))
            ->setParameter('jsonapi_morph_types', $storedTypes)
            ->getQuery()
            ->getScalarResult();

        $ids = [];
        foreach ($rows as $row) {
            $id = \is_array($row) ? $row['id'] ?? null : null;
            // An id hydrated to a value object, such as a Uuid, is its string form.
            $id = $id instanceof \Stringable ? (string) $id : $id;
            if (\is_int($id) || (\is_string($id) && $id !== '')) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The values among `$values` a stored id column of `$metadata` can hold. An integer
     * column keeps only integers and digit strings, so a wire id another form of the same
     * key takes is not bound as a number it never was. A text column compares each integer
     * as its string, since a list binds as the type of its first value, and on PostgreSQL,
     * which refuses a text parameter that isn't UTF-8, drops a raw byte form no text column
     * there can hold.
     *
     * @param ClassMetadata<object>|null $metadata
     * @param list<mixed>                $values
     *
     * @return list<mixed>
     */
    private function comparableIds(QueryBuilder $query, ?ClassMetadata $metadata, string $idField, array $values): array
    {
        $type = $metadata !== null && $metadata->hasField($idField) ? $metadata->getTypeOfField($idField) : null;
        // A key a decoder gives as a value object, such as a Uuid, is stored as its string form.
        $values = \array_map(static fn(mixed $value): mixed => \is_object($value) && $value instanceof \Stringable ? (string) $value : $value, $values);
        if (\in_array($type, self::INTEGER_ID_TYPES, true)) {
            return \array_values(\array_filter($values, static fn(mixed $value): bool => \is_int($value) || (\is_string($value) && \preg_match('/^-?\d+$/', $value) === 1)));
        }
        if (\in_array($type, self::TEXT_ID_TYPES, true)) {
            $postgres = $query->getEntityManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform;
            $values = \array_map(static fn(mixed $value): mixed => \is_int($value) ? (string) $value : $value, $values);

            return \array_values($postgres ? \array_filter($values, static fn(mixed $value): bool => !\is_string($value) || \mb_check_encoding($value, 'UTF-8')) : $values);
        }

        return \array_values($values);
    }

    /**
     * `$typeField` among `$stored` and, when the request names ids, `$idField` among
     * them, as predicates on `$predicateOn` whose parameters bind on `$bindOn`.
     *
     * @param list<string>     $stored
     * @param list<mixed>|null $ids
     */
    private function morphPredicate(QueryBuilder $bindOn, QueryBuilder $predicateOn, string $alias, string $typeField, array $stored, string $idField, ?array $ids): QueryBuilder
    {
        if ($stored === [] || $ids === []) {
            return $predicateOn->andWhere('1 = 0');
        }

        $types = $this->placeholder($bindOn);
        $bindOn->setParameter($types, $stored);
        $predicateOn->andWhere(\sprintf('%s IN (:%s)', $this->path($typeField, $alias), $types));
        if ($ids === null) {
            return $predicateOn;
        }

        $metadata = $this->metadataOfAlias($predicateOn, $alias);
        $ids = $this->comparableIds($bindOn, $metadata, $idField, $ids);
        if ($ids === []) {
            return $predicateOn->andWhere('1 = 0');
        }
        $placeholder = $this->placeholder($bindOn);
        $bindOn->setParameter($placeholder, ...$this->listParameter($bindOn, $metadata, $idField, $ids));

        return $predicateOn->andWhere(\sprintf('%s IN (:%s)', $this->path($idField, $alias), $placeholder));
    }

    private function whereThrough(QueryBuilder $query, WhereThrough $filter, mixed $value, string $alias): QueryBuilder
    {
        // A pivot row's path walks its entity's associations, which the related type's
        // relations core resolved the path against say nothing about.
        $onRelation = $alias !== 'pivot' && $this->endsOnRelation($filter->resolved);
        $expected = $onRelation ? $filter->storageValue($value) : $value;
        $segments = ThroughPath::split($this->pivotColumn($filter->path, $alias));

        $exists = $query->expr()->exists(
            $this->existsSubquery(
                $query,
                $segments,
                function (QueryBuilder $sub, string $leafAlias, string $leafField, ClassMetadata $leafMetadata) use ($query, $filter, $expected, $onRelation): void {
                    // The predicate TEXT goes on the subquery (via its leaf alias);
                    // the placeholder name and the bound value go on the OUTER $query,
                    // which executes the embedded EXISTS — so a placeholder collision
                    // across several traversal filters on one query cannot happen.
                    // A column that holds an association's foreign key compares like it.
                    $leafField = $leafField === '' ? '' : DoctrineIdentifiers::foreignKeyAssociation($leafMetadata, $leafField) ?? $leafField;
                    if ($leafField !== '' && !$leafMetadata->hasAssociation($leafField)) {
                        $this->applyComparison($query, $sub, $leafAlias . '.' . $leafField, $filter->operator, $expected, $filter->key());

                        return;
                    }

                    // A relationship leaf compares the related entity's id, and an
                    // association leaf the id of the entity it holds.
                    [$path, $metadata] = $leafField === ''
                        ? [DoctrineIdentifiers::path($leafMetadata, $leafAlias), $leafMetadata]
                        : ['IDENTITY(' . $leafAlias . '.' . $leafField . ')', $query->getEntityManager()->getClassMetadata($leafMetadata->getAssociationTargetClass($leafField))];
                    // Core decoded a relationship leaf's wire id already; an association
                    // of an entity no relation names decodes through its class's type.
                    if (!$onRelation) {
                        $expected = $this->decodedIds($metadata, $this->paths?->named() ?? [], [$expected])[0];
                    }
                    $placeholder = $this->placeholder($query);
                    $ids = new DoctrineIdentifiers($query->getEntityManager());
                    $forms = $this->keyForms($ids, $metadata, [$expected]);
                    if (\count($forms) > 1) {
                        $sub->andWhere(\sprintf('%s %s (:%s)', $path, $this->idOperator($filter) === '<>' ? 'NOT IN' : 'IN', $placeholder));
                        $ids->bindList($query, $placeholder, $metadata, $forms);

                        return;
                    }
                    $sub->andWhere(\sprintf('%s %s :%s', $path, $this->idOperator($filter), $placeholder));
                    $ids->bind($query, $placeholder, $metadata, $expected);
                },
                $alias,
                $onRelation,
            )->getDQL(),
        );

        return $query->andWhere($exists);
    }

    /**
     * Traversal set predicate ({@see WhereThroughIn}): {@see whereThrough()}'s one
     * correlated `EXISTS` with an `IN` over the requested list at the leaf, so the
     * query carries one subquery however many values are requested. A relationship
     * leaf compares the related entity's id with the decoded storage keys, bound
     * through the id's Doctrine type. An empty list matches nothing, with no `IN ()`.
     */
    private function whereThroughIn(QueryBuilder $query, WhereThroughIn $filter, mixed $value, string $alias): QueryBuilder
    {
        $onRelation = $alias !== 'pivot' && $this->endsOnRelation($filter->resolved);
        $values = $onRelation ? $filter->storageValues($value) : $filter->listValue()->members($value);
        if ($values === []) {
            return $query->andWhere('1 = 0');
        }

        $segments = ThroughPath::split($this->pivotColumn($filter->path, $alias));

        $exists = $query->expr()->exists(
            $this->existsSubquery(
                $query,
                $segments,
                function (QueryBuilder $sub, string $leafAlias, string $leafField, ClassMetadata $leafMetadata) use ($query, $values, $onRelation): void {
                    $placeholder = $this->placeholder($query);
                    // A column that holds an association's foreign key compares like it.
                    $leafField = $leafField === '' ? '' : DoctrineIdentifiers::foreignKeyAssociation($leafMetadata, $leafField) ?? $leafField;
                    if ($leafField !== '' && !$leafMetadata->hasAssociation($leafField)) {
                        $sub->andWhere(\sprintf('%s.%s IN (:%s)', $leafAlias, $leafField, $placeholder));
                        $query->setParameter($placeholder, ...$this->listParameter($query, $leafMetadata, $leafField, $this->setForms($query, $leafMetadata, $leafField, $values)));

                        return;
                    }

                    [$path, $metadata] = $leafField === ''
                        ? [DoctrineIdentifiers::path($leafMetadata, $leafAlias), $leafMetadata]
                        : ['IDENTITY(' . $leafAlias . '.' . $leafField . ')', $query->getEntityManager()->getClassMetadata($leafMetadata->getAssociationTargetClass($leafField))];
                    $sub->andWhere(\sprintf('%s IN (:%s)', $path, $placeholder));
                    $ids = new DoctrineIdentifiers($query->getEntityManager());
                    $ids->bindList($query, $placeholder, $metadata, $this->keyForms($ids, $metadata, $onRelation ? $values : $this->decodedIds($metadata, $this->paths?->named() ?? [], $values)));
                },
                $alias,
                $onRelation,
            )->getDQL(),
        );

        return $query->andWhere($exists);
    }

    /**
     * @phpstan-assert-if-true !null $path
     */
    private function endsOnRelation(?ThroughPath $path): bool
    {
        return $path !== null && $path->endsOnRelation();
    }

    /**
     * The DQL operator a traversal comparing an id applies: inequality for a negated
     * operator, equality for any other.
     */
    private function idOperator(WhereThrough $filter): string
    {
        return \in_array($filter->operator, ['!=', '<>'], true) ? '<>' : '=';
    }

    /**
     * A filter reaching through relations ({@see FiltersThrough}): one correlated `EXISTS`
     * joining every relation of the path, each scoped by {@see scopeHop()} as a traversal's
     * are, with the filter applied at the entity the last join reaches through its own
     * arm. The leaf's parameters move onto the outer query, which executes the `EXISTS`. A
     * relation that holds nothing gives the `EXISTS` no row, so it never matches. An
     * existence filter at the end of the path tests the relation the reached row holds, as
     * one more scoped hop.
     */
    private function through(QueryBuilder $query, FiltersThrough $filter, mixed $value, string $alias): QueryBuilder
    {
        $leafFilter = $filter->atLeaf();
        $path = $filter->resolvedThrough();
        \assert($path !== null);
        $leafValue = $filter->leafValue($value);
        $stem = 'jsonapi_through_' . ++$this->subqueries . '_';

        $hops = \array_map(static fn(RelationHop $hop): array => [$hop->storage(), $hop->relation, $hop->pivot], $path->hops);
        if ($path->startsWithPivot()) {
            if ($alias !== 'pivot') {
                throw new \LogicException(\sprintf('Filter "%s" reaches through "%s", which starts at the pivot row of the relation it runs under, but it runs on a query that joins no pivot row.', $filter->key(), $path->path));
            }
            $hops = \array_slice($hops, 1);
            if ($hops === []) {
                $this->applyThroughLeaf($query, $query, 'pivot', $leafFilter, $leafValue, $path, $stem);

                return $query;
            }
        }

        return $query->andWhere($this->reaches(
            $query,
            $hops,
            function (QueryBuilder $bindOn, QueryBuilder $sub, string $leafAlias) use ($leafFilter, $leafValue, $path, $stem): void {
                $this->applyThroughLeaf($bindOn, $sub, $leafAlias, $leafFilter, $leafValue, $path, $stem);
            },
            $alias,
            \sprintf('Filter "%s" reaches through "%s"', $filter->key(), $path->path),
        ));
    }

    /**
     * The predicate matching the row under `$alias` when `$hops`, relations each walked from
     * the row before it, reach a row `$leaf` admits: one correlated `EXISTS` over them
     * ({@see walk()}). An inverse relation's rows may also store the member's wire id, which
     * SQL can't join, so for each such hop the members {@see encodedMembers()} finds match by
     * key as well: the row itself at the first hop, and otherwise a row the hops before it
     * reach.
     *
     * @param non-empty-list<array{string, ?RelationInterface, bool}>    $hops    each hop's storage segment, its relation and whether it walks to the relation's pivot row
     * @param (\Closure(QueryBuilder, QueryBuilder, string): void)|null $leaf    narrows the reached alias of the second query, binding on the first
     * @param string                                                    $subject the filter and its path, for an error
     * @param array<int, non-empty-list<mixed>>|null                    $members the encoded members of each hop, `null` to read them
     */
    private function reaches(QueryBuilder $query, array $hops, ?\Closure $leaf, string $alias, string $subject = '', ?array $members = null): string
    {
        $members ??= $this->encodedMembers($query->getEntityManager(), $hops, $leaf, $subject);
        $alternatives = [(string) $query->expr()->exists($this->walk($query, $hops, $leaf, $alias, $subject)->getDQL())];
        foreach ($members as $index => $keys) {
            $relation = $hops[$index][1];
            \assert($relation instanceof BelongsToMany);
            $holds = function (QueryBuilder $on, string $memberAlias) use ($query, $relation, $keys): string {
                $metadata = $this->metadataOfAlias($on, $memberAlias)
                    ?? throw new \LogicException(\sprintf('The QueryBuilder has no entity at alias "%s" to filter on.', $memberAlias));

                return (new InverseRowJoin($query->getEntityManager()))->holds($query, $metadata, $memberAlias, $this->memberKey($relation)[0], $keys, 'jsonapi_inverse_members_' . ++$this->subqueries);
            };
            $before = \array_slice($hops, 0, $index);
            $alternatives[] = $before === [] ? $holds($query, $alias) : (string) $query->expr()->exists($this->walk(
                $query,
                $before,
                static function (QueryBuilder $bindOn, QueryBuilder $sub, string $memberAlias) use ($holds): void {
                    $sub->andWhere($holds($sub, $memberAlias));
                },
                $alias,
                $subject,
            )->getDQL());
        }

        return \count($alternatives) === 1 ? $alternatives[0] : \sprintf('(%s)', \implode(' OR ', $alternatives));
    }

    /**
     * The keys of the members each inverse relation among `$hops` links by wire id to an
     * owner that its type's scope, the hops after it and `$leaf` admit, by the hop's index.
     * One query per inverse relation of a type with an id encoder, the last hop's first, since
     * an earlier one's owners may reach a later one's members. No other hop runs any.
     *
     * @param list<array{string, ?RelationInterface, bool}>              $hops
     * @param (\Closure(QueryBuilder, QueryBuilder, string): void)|null $leaf
     *
     * @return array<int, non-empty-list<mixed>>
     */
    private function encodedMembers(EntityManagerInterface $entityManager, array $hops, ?\Closure $leaf, string $subject): array
    {
        foreach ($hops as [, $relation]) {
            if ($relation !== null && $this->paths?->refuses($relation) === true) {
                return [];
            }
        }

        $members = [];
        foreach (\array_reverse($hops, true) as $index => [, $relation]) {
            if (!$relation instanceof BelongsToMany || !$relation->isInverse()) {
                continue;
            }
            [$alternateKey, $encoder, $class] = $this->memberKey($relation);
            $association = $encoder === null || $class === null || $this->pivotAssociation === null ? null : ($this->pivotAssociation)($relation, $class);
            if ($encoder === null || $class === null || $association?->inverse === null) {
                continue;
            }

            $join = new InverseRowJoin($entityManager);
            $stem = 'jsonapi_inverse_' . ++$this->subqueries;
            $ownerAlias = $stem . '_owner';
            $rows = $join->rows($association, $stem . '_row', $ownerAlias, $entityManager->getClassMetadata($class), $alternateKey);
            $this->scopeHop($rows, $rows, $ownerAlias, $entityManager->getClassMetadata($entityManager->getClassMetadata($association->entityClass)->getAssociationTargetClass($association->farProperty)), $relation);

            $after = \array_slice($hops, $index + 1);
            if ($after !== []) {
                $reached = [];
                foreach ($members as $later => $keys) {
                    $reached[$later - $index - 1] = $keys;
                }
                $rows->andWhere($this->reaches($rows, $after, $leaf, $ownerAlias, $subject, $reached));
            } elseif ($leaf !== null) {
                $leaf($rows, $rows, $ownerAlias);
            }

            $keys = $join->decodedKeys($rows, $association, $entityManager->getClassMetadata($class), $alternateKey, $encoder);
            if ($keys !== []) {
                $members[$index] = $keys;
            }
        }

        return $members;
    }

    /**
     * How the link rows of an inverse relation hold its members' keys: the member's
     * alternate-key field when they hold that, the member type's id encoder, and the entity
     * serving the type.
     *
     * @return array{?string, ?IdEncoderInterface, ?class-string}
     */
    private function memberKey(BelongsToMany $relation): array
    {
        $inverse = $relation->inverseLinkRows();
        if ($inverse === null || $this->keyOf === null) {
            return [null, null, null];
        }
        [$alternateKey, $encoder] = ($this->keyOf)($inverse->memberType);

        return [$inverse->storesAlternateKeys() ? $alternateKey : null, $encoder, $this->entityClassFor !== null ? ($this->entityClassFor)($inverse->memberType) : null];
    }

    /**
     * Applies a `->through()` filter's leaf at `$leafAlias` of `$sub`: an existence filter
     * tests the relation the reached row holds as one more scoped hop, any other filter
     * runs through its own arm with its value decoded already. The leaf's parameters move
     * onto the outer `$query`, which executes the `EXISTS`.
     */
    private function applyThroughLeaf(QueryBuilder $query, QueryBuilder $sub, string $leafAlias, FilterInterface $leafFilter, mixed $leafValue, RelationPath $path, string $stem): void
    {
        [$decoded, $placeholders, $idLeaf] = [$this->decodedLeaf, $this->placeholderStem, $this->idLeaf];
        $this->decodedLeaf = true;
        $this->placeholderStem = $stem;
        $leafMetadata = $path->leafId() !== null ? $this->metadataOfAlias($sub, $leafAlias) : null;
        if ($leafMetadata !== null) {
            $this->idLeaf = [$leafAlias, $path->leafColumn(), DoctrineIdentifiers::idField($leafMetadata, $path->leafColumn())];
        }
        try {
            $leafRelation = $path->leafRelation();
            if ($leafRelation !== null && ($leafFilter instanceof WhereHas || $leafFilter instanceof WhereDoesntHave)) {
                $reaches = $this->reaches($sub, [[$leafRelation->column() ?? $leafRelation->name(), $leafRelation, false]], null, $leafAlias);
                $sub->andWhere($leafFilter instanceof WhereDoesntHave ? \sprintf('NOT (%s)', $reaches) : $reaches);
            } else {
                $this->applyOn($leafFilter, $sub, $leafValue, $leafAlias);
            }
        } finally {
            [$this->decodedLeaf, $this->placeholderStem, $this->idLeaf] = [$decoded, $placeholders, $idLeaf];
        }
        if ($sub === $query) {
            return;
        }
        // The leaf bound on the subquery; the outer query executes it. A name the
        // outer query binds already is an extension's, bound to the same value.
        foreach ($sub->getParameters() as $parameter) {
            if ($query->getParameter($parameter->getName()) === null) {
                $query->getParameters()->add($parameter);
            }
        }
    }

    /**
     * The correlated subquery reaching `$hops` from the row under `$alias`, narrowed by
     * `$leaf` at the last. With a pivot row among them it roots on a copy of that row and
     * joins each hop: a relation as {@see joinHop()} does, and a `pivot` hop the association
     * entity's rows linking the current row to a member, with that member joined and
     * scoped by its type's query extensions, so a link to a hidden member never matches.
     * Every relation the pivot row holds is scoped the same way.
     *
     * @param non-empty-list<array{string, ?RelationInterface, bool}>    $hops
     * @param (\Closure(QueryBuilder, QueryBuilder, string): void)|null $leaf
     */
    private function walk(QueryBuilder $query, array $hops, ?\Closure $leaf, string $alias, string $subject): QueryBuilder
    {
        if (!\in_array(true, \array_column($hops, 2), true)) {
            return $this->existsSubquery(
                $query,
                \array_column($hops, 0),
                $leaf === null ? null : static function (QueryBuilder $sub, string $leafAlias) use ($query, $leaf): void {
                    $leaf($query, $sub, $leafAlias);
                },
                $alias,
                true,
                \array_column($hops, 1),
            );
        }

        $entityManager = $query->getEntityManager();
        $ownerMetadata = $this->metadataOfAlias($query, $alias)
            ?? throw new \LogicException(\sprintf('The QueryBuilder has no entity at alias "%s" to filter on.', $alias));
        $walk = 'jsonapi_has_' . ++$this->subqueries;
        $current = $walk . '_owner';
        $sub = $entityManager->createQueryBuilder()
            ->select('1')
            ->from($ownerMetadata->getName(), $current)
            ->where(\sprintf('%s = %s', DoctrineIdentifiers::entity($ownerMetadata, $current), DoctrineIdentifiers::entity($ownerMetadata, $alias)));
        $currentMetadata = $ownerMetadata;

        foreach ($hops as $index => [$segment, $relation, $toPivot]) {
            if (!$toPivot) {
                [$current, $currentMetadata] = $this->joinHop($sub, $current, $currentMetadata, $segment, $relation, $query);
                $this->scopeHop($query, $sub, $current, $currentMetadata, $relation);

                continue;
            }

            /** @var class-string $ownerClass */
            $ownerClass = $currentMetadata->getName();
            $association = $relation instanceof BelongsToMany && $this->pivotAssociation !== null ? ($this->pivotAssociation)($relation, $ownerClass) : null;
            if ($association === null) {
                throw new \LogicException(\sprintf('%s, but the Doctrine provider reads no pivot rows of "%s" from %s.', $subject, $relation?->name() ?? $segment, $ownerClass));
            }
            $row = $walk . '_row' . $index;
            $member = $walk . '_member' . $index;
            $sub->innerJoin($association->entityClass, $row, 'WITH', DoctrineIdentifiers::joins($row . '.' . $association->parentProperty, $currentMetadata, $current))
                ->innerJoin(\sprintf('%s.%s', $row, $association->farProperty), $member);
            $rowMetadata = $entityManager->getClassMetadata($association->entityClass);
            $this->scopeHop($query, $sub, $member, $entityManager->getClassMetadata($rowMetadata->getAssociationTargetClass($association->farProperty)), $relation);
            [$current, $currentMetadata] = [$row, $rowMetadata];
        }

        if ($leaf !== null) {
            $leaf($query, $sub, $current);
        }

        return $sub;
    }

    /**
     * Author-supplied relationship-existence predicate ({@see WhereHasMatching}):
     * a single relationship hop whose related root is narrowed by a {@see \Doctrine\Common\Collections\Criteria}
     * (applied with `addCriteria` on the related root) or a raw-subquery closure.
     * Feeds the SAME {@see existsSubquery()} builder; the related entity stays the
     * subquery root so both narrowing surfaces hang off it naturally.
     */
    private function whereHasMatching(QueryBuilder $query, WhereHasMatching $filter, mixed $value, string $alias): QueryBuilder
    {
        $criteria = $filter->criteria;
        $build = $filter->build;
        $relation = $this->paths?->relationAt($filter->relationship);
        if ($relation instanceof BelongsToMany && $relation->isInverse()) {
            throw self::matchingAcrossInverse($filter, $relation);
        }

        $exists = $query->expr()->exists(
            $this->existsSubquery(
                $query,
                [$this->pivotColumn($filter->relationship, $alias)],
                static function (QueryBuilder $sub, string $relatedAlias) use ($query, $criteria, $build, $value): void {
                    // The leaf segment IS the related root for a single hop, so
                    // the author narrows the related root directly.
                    if ($criteria !== null) {
                        $sub->addCriteria($criteria);
                    }

                    if ($build !== null) {
                        $build($sub, $relatedAlias, $value);
                    }

                    // Bound parameters (addCriteria's auto-named bindings or the
                    // closure's own) live on the subquery; lift them onto the
                    // OUTER $query, which executes the embedded EXISTS (only its DQL
                    // string is taken from $sub, so $sub needs no parameters itself).
                    foreach ($sub->getParameters() as $parameter) {
                        $query->getParameters()->add($parameter);
                    }
                },
                $alias,
            )->getDQL(),
        );

        return $query->andWhere($exists);
    }

    /**
     * The refusal of a {@see WhereHasMatching} over an inverse relation, whose members are
     * reached through another type's link rows.
     */
    public static function matchingAcrossInverse(WhereHasMatching $filter, BelongsToMany $relation): \LogicException
    {
        return new \LogicException(\sprintf(
            'Filter "%s" is a WhereHasMatching over "%s", the inverse of the relation "%s", which it can\'t cross. Use WhereHas, or a filter with ->through(\'%s\').',
            $filter->key(),
            $relation->name(),
            $relation->inverseOf(),
            $relation->name(),
        ));
    }

    /**
     * The ONE correlated `EXISTS` subquery builder behind every relationship
     * filter. `$segments` is the dotted path: the first segment is the
     * relationship off the entity `$alias` names on the outer query (its TARGET
     * becomes the subquery root — the RELATED entity, so an author predicate hangs
     * off it), each subsequent
     * intermediate segment is a further relationship joined in turn, and the LAST
     * segment is the leaf attribute. A length-1 path is the degenerate case
     * (relationship only, no further hops, no leaf attribute).
     *
     * The subquery roots on the related entity and correlates back to the outer
     * owner, the entity at `$alias`, by a membership `IN`-subquery on the owning
     * association. That is the outer root on a collection read and the joined
     * related entity on a relation count or window, so the filter tests the counted
     * member rather than its parent. The membership subquery is uniform for
     * to-one and to-many, owning-side and many-to-many, and never needs the
     * inverse field, so the related root is the builder's first alias and
     * `addCriteria` / the traversal joins both target it.
     *
     * `$applyLeaf` (null for pure existence) receives `(subquery, leafAlias, leafField,
     * leafMetadata)` to add the leaf predicate: `leafAlias` is the alias the final hop
     * reached, `leafField` the leaf attribute name (empty for a length-1 path or a
     * relationship leaf) and `leafMetadata` the entity `leafAlias` names.
     *
     * With `$leafIsRelation` every segment is a relationship, the last one included, so
     * each is joined and `leafAlias` is the related entity whose id the leaf compares.
     *
     * With `$relations` the declared relation each segment walks is given rather than read
     * off the paths, as a `->through()` path's resolution names them.
     *
     * @param list<string>                                                      $segments  the dotted path's segments (≥ 1)
     * @param \Closure(QueryBuilder, string, string, ClassMetadata<object>): void|null $applyLeaf
     * @param list<?RelationInterface>|null                                      $relations
     */
    private function existsSubquery(QueryBuilder $query, array $segments, ?\Closure $applyLeaf, string $alias, bool $leafIsRelation = false, ?array $relations = null): QueryBuilder
    {
        $ownerMetadata = $this->metadataOfAlias($query, $alias)
            ?? throw new \LogicException(\sprintf('The QueryBuilder has no entity at alias "%s" to filter on.', $alias));
        $ownerEntity = $ownerMetadata->getName();

        $entityManager = $query->getEntityManager();
        $relations ??= $this->relationsFrom($alias, $segments);

        // The first segment is the owning relationship; resolve its target as the
        // RELATED root and split off any remaining intermediate relationships and
        // the leaf attribute. A pivot belongsToMany reaches its target through its
        // association entity.
        $pivot = $this->pivotHop($ownerMetadata, $segments[0], $relations[0] ?? null);
        $foreignKey = $pivot === null ? $this->foreignKeyHop($relations[0] ?? null) : null;
        $firstSegment = $segments[0];
        if ($pivot !== null) {
            $relatedClass = $entityManager->getClassMetadata($pivot->entityClass)->getAssociationTargetClass($pivot->farProperty);
        } elseif ($foreignKey !== null) {
            $relatedClass = $foreignKey[1];
        } else {
            $firstSegment = $this->assertAssociation($ownerMetadata, $segments[0]);
            $relatedClass = $ownerMetadata->getAssociationTargetClass($firstSegment);
        }

        $subQuery = $entityManager->createQueryBuilder();

        // A per-subquery alias stem so several relationship filters on one query keep
        // distinct subquery scopes. A counter rather than the builder's object id: a
        // group builds its children's subqueries one after another, and a freed
        // builder's id is reused.
        $stem = 'jsonapi_has_' . ++$this->subqueries;
        $relatedAlias = $stem . '_rel';

        $subQuery
            ->select('1')
            ->from($relatedClass, $relatedAlias);

        // Correlate the related root back to the outer owner via a membership
        // IN-subquery on the owning association (mirrors RelationScope's subquery
        // branch): the inner-inner subquery roots on the owner, joins the first hop,
        // selects the related ids, and is correlated to the outer root by alias.
        $relatedMetadata = $entityManager->getClassMetadata($relatedClass);
        $membership = null;
        if ($foreignKey !== null) {
            // A relation read through a foreign key reaches the rows whose key names the owner.
            $subQuery->andWhere($this->correlateForeignKey($query, $foreignKey[0], $relations[0] ?? null, $relatedMetadata, $relatedAlias, $ownerMetadata, $alias));
        } elseif ($pivot?->inverse !== null) {
            // An inverse's members own the link rows that name the owner.
            $rowAlias = $stem . '_row';
            $subQuery->innerJoin($pivot->entityClass, $rowAlias, 'WITH', DoctrineIdentifiers::joins($rowAlias . '.' . $pivot->farProperty, $relatedMetadata, $relatedAlias))
                ->andWhere($this->joinsParent($query, $pivot, $rowAlias, $ownerMetadata, $alias));
        } elseif ($pivot !== null) {
            // A pivot's members are the far ids of the owner's association rows.
            $rowAlias = $stem . '_row';
            $membership = $entityManager->createQueryBuilder()
                ->select(DoctrineIdentifiers::fieldPath($entityManager->getClassMetadata($pivot->entityClass), $rowAlias, $pivot->farProperty))
                ->from($pivot->entityClass, $rowAlias)
                ->where(DoctrineIdentifiers::joins($rowAlias . '.' . $pivot->parentProperty, $ownerMetadata, $alias));
        } else {
            $ownerAlias = $stem . '_owner';
            $membershipAlias = $stem . '_member';
            $membership = $entityManager->createQueryBuilder()
                ->select(DoctrineIdentifiers::path($relatedMetadata, $membershipAlias))
                ->from($ownerEntity, $ownerAlias)
                ->innerJoin(\sprintf('%s.%s', $ownerAlias, $firstSegment), $membershipAlias)
                ->where(\sprintf('%s = %s', DoctrineIdentifiers::entity($ownerMetadata, $ownerAlias), DoctrineIdentifiers::entity($ownerMetadata, $alias)));
        }
        if ($membership !== null) {
            $subQuery->andWhere($subQuery->expr()->in(
                DoctrineIdentifiers::path($relatedMetadata, $relatedAlias),
                $membership->getDQL(),
            ));
        }
        $this->scopeHop($query, $subQuery, $relatedAlias, $relatedMetadata, $relations[0] ?? null);

        // Chain the remaining intermediate relationship segments off the related
        // root, resolving each as an association at build time; the final segment
        // is the leaf attribute (validated as a field, not joined).
        $currentAlias = $relatedAlias;
        $currentMetadata = $entityManager->getClassMetadata($relatedClass);
        $leafField = '';

        // A path of one segment ends on that relationship, as does one whose last
        // segment is an association no foreign key of the entity before it holds: a
        // to-many, or the inverse side of a to-one. Either is joined, and the leaf
        // compares the id of the entity it reaches.
        $last = $segments[\count($segments) - 1];
        $joinsLeaf = $leafIsRelation || \count($segments) === 1;
        $intermediate = $joinsLeaf ? \array_slice($segments, 1) : \array_slice($segments, 1, -1);
        foreach ($intermediate as $offset => $segment) {
            [$currentAlias, $currentMetadata] = $this->joinHop($subQuery, $currentAlias, $currentMetadata, $segment, $relations[$offset + 1] ?? null, $query);
            $this->scopeHop($query, $subQuery, $currentAlias, $currentMetadata, $relations[$offset + 1] ?? null);
        }

        if (!$joinsLeaf) {
            if ($currentMetadata->hasAssociation($last) && ($currentMetadata->isCollectionValuedAssociation($last) || $currentMetadata->isAssociationInverseSide($last))) {
                [$currentAlias, $currentMetadata] = $this->joinHop($subQuery, $currentAlias, $currentMetadata, $last, null);
                $this->scopeHop($query, $subQuery, $currentAlias, $currentMetadata, $relations[\count($segments) - 1] ?? null);
            } else {
                $leafField = $this->assertLeaf($currentMetadata, $last);
            }
        }

        if ($applyLeaf !== null) {
            $applyLeaf($subQuery, $currentAlias, $leafField, $currentMetadata);
        }

        return $subQuery;
    }

    /**
     * The declared relations the path `$segments` walks from the row under `$alias`. A pivot
     * row's own paths walk the relations its association entity holds, not the related type's.
     *
     * @param list<string> $segments
     *
     * @return list<RelationInterface>
     */
    private function relationsFrom(string $alias, array $segments): array
    {
        return $alias === 'pivot'
            ? $this->paths?->pivotRelationsAlong('pivot.' . \implode('.', $segments)) ?? []
            : $this->paths?->relationsAlong(\implode('.', $segments)) ?? [];
    }

    /**
     * Keeps the rows `$alias` reaches through `$relation` to those its related type's
     * query extensions admit, as the related endpoint's read does, so a row the scope
     * hides never matches. A relation the caller may not read admits none. The extensions
     * run on a subquery rooted on the related entity, and their parameters move onto the
     * outer `$query`, which executes the embedded `EXISTS`.
     *
     * @param ClassMetadata<object> $metadata the entity `$alias` names
     */
    private function scopeHop(QueryBuilder $query, QueryBuilder $subQuery, string $alias, ClassMetadata $metadata, ?RelationInterface $relation): void
    {
        $paths = $this->paths;
        if ($relation === null || $paths === null) {
            return;
        }

        if ($paths->refuses($relation)) {
            $subQuery->andWhere('1 = 0');

            return;
        }

        $types = $relation->relatedTypes();
        $extensions = $this->extensionsFor !== null && \count($types) === 1 ? ($this->extensionsFor)($types[0]) : [];
        if ($extensions === []) {
            return;
        }

        $condition = ExtensionScope::condition($query, $alias, $metadata, $types[0], $extensions, $paths->request());
        if ($condition !== null) {
            $subQuery->andWhere($condition);
        }
    }

    /**
     * Joins the hop `$segment` names off `$alias` on the subquery, through a Doctrine
     * association or a pivot `belongsToMany`'s association entity, and returns the new
     * alias and the metadata of the entity it reaches.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return array{string, ClassMetadata<object>}
     */
    private function joinHop(QueryBuilder $subQuery, string $alias, ClassMetadata $metadata, string $segment, ?RelationInterface $relation, ?QueryBuilder $bindOn = null): array
    {
        $entityManager = $subQuery->getEntityManager();
        $nextAlias = $alias . '_' . $segment;
        $foreignKey = $this->foreignKeyHop($relation);
        if ($foreignKey !== null) {
            $related = $entityManager->getClassMetadata($foreignKey[1]);
            $subQuery->innerJoin($foreignKey[1], $nextAlias, 'WITH', $this->correlateForeignKey($bindOn ?? $subQuery, $foreignKey[0], $relation, $related, $nextAlias, $metadata, $alias));

            return [$nextAlias, $related];
        }
        $pivot = $this->pivotHop($metadata, $segment, $relation);
        if ($pivot !== null) {
            $rowAlias = $nextAlias . '_row';
            $subQuery
                ->innerJoin($pivot->entityClass, $rowAlias, 'WITH', $this->joinsParent($bindOn ?? $subQuery, $pivot, $rowAlias, $metadata, $alias))
                ->innerJoin(\sprintf('%s.%s', $rowAlias, $pivot->farProperty), $nextAlias);

            return [$nextAlias, $entityManager->getClassMetadata($entityManager->getClassMetadata($pivot->entityClass)->getAssociationTargetClass($pivot->farProperty))];
        }

        $association = $this->assertAssociation($metadata, $segment);
        $subQuery->innerJoin(\sprintf('%s.%s', $alias, $association), $nextAlias);

        return [$nextAlias, $entityManager->getClassMetadata($metadata->getAssociationTargetClass($association))];
    }

    /**
     * The condition joining a pivot's association rows under `$rowAlias` to the row under
     * `$alias` whose relation it is: its `ManyToOne`, or on an inverse relation the stored
     * type and key, their parameters bound on `$bindOn`, which executes the `EXISTS`.
     *
     * @param ClassMetadata<object> $metadata the entity `$alias` names
     */
    private function joinsParent(QueryBuilder $bindOn, PivotAssociation $pivot, string $rowAlias, ClassMetadata $metadata, string $alias): string
    {
        if ($pivot->inverse === null) {
            return DoctrineIdentifiers::joins($rowAlias . '.' . $pivot->parentProperty, $metadata, $alias);
        }

        return (new InverseRowJoin($bindOn->getEntityManager()))->condition(
            $bindOn,
            $pivot,
            $rowAlias,
            $metadata,
            $alias,
            $pivot->inverse->storesAlternateKeys() && $this->keyOf !== null ? ($this->keyOf)($pivot->inverse->memberType)[0] : null,
            'jsonapi_inverse_hop_' . ++$this->subqueries,
        );
    }

    /**
     * The foreign key `$relation` reads through and the entity serving its related type,
     * when it declares one, so a hop over it reaches the rows whose key names the owner
     * rather than walking the owner's mapping.
     *
     * @return array{ForeignKey, class-string}|null
     */
    private function foreignKeyHop(?RelationInterface $relation): ?array
    {
        if ($relation === null) {
            return null;
        }

        $foreignKey = $this->paths?->foreignKeyOf($relation);
        $relatedType = $relation->relatedTypes()[0] ?? null;
        if ($foreignKey === null || $relatedType === null) {
            return null;
        }

        $class = $this->entityClassFor !== null ? ($this->entityClassFor)($relatedType) : null;
        if ($class === null) {
            throw new \LogicException(\sprintf('Relation "%s" reads through the foreign key "%s" of type "%s", which no Doctrine entity serves, so a filter can\'t reach through it.', $relation->name(), $foreignKey->name, $relatedType));
        }

        return [$foreignKey, $class];
    }

    /**
     * The condition joining the rows under `$relatedAlias` to the owner under `$ownerAlias`
     * through `$foreignKey`, binding a polymorphic key's stored types on `$bindOn`.
     *
     * @param ClassMetadata<object> $related
     * @param ClassMetadata<object> $owner
     */
    private function correlateForeignKey(QueryBuilder $bindOn, ForeignKey $foreignKey, ?RelationInterface $relation, ClassMetadata $related, string $relatedAlias, ClassMetadata $owner, string $ownerAlias): string
    {
        return ForeignKeyScope::correlate($bindOn, $related, $relatedAlias, $foreignKey, $this->foreignKeyOwnerType($foreignKey, $relation, $owner), $owner, $ownerAlias, $this->placeholder($bindOn));
    }

    /**
     * The type of the owner a polymorphic foreign key names: among the MorphTo's types,
     * the one whose resource declares `$relation`, else the one whose entity the owner is.
     * Any other foreign key names no type.
     *
     * @param ClassMetadata<object> $owner
     */
    private function foreignKeyOwnerType(ForeignKey $foreignKey, ?RelationInterface $relation, ClassMetadata $owner): string
    {
        $morph = $foreignKey->morphColumns();
        if ($morph === null) {
            return '';
        }

        $byClass = null;
        foreach ($morph->types as $type) {
            if ($relation !== null && $this->paths?->declares($type, $relation) === true) {
                return $type;
            }
            $class = $this->entityClassFor !== null ? ($this->entityClassFor)($type) : null;
            if ($byClass === null && $class !== null && \is_a($owner->getName(), $class, true)) {
                $byClass = $type;
            }
        }

        return $byClass ?? '';
    }

    /**
     * Asserts `$segment` names a Doctrine association on `$metadata` and returns it,
     * validating the identifier first so a declaration typo fails loudly rather than
     * reaching the DQL parser interpolated.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function assertAssociation(ClassMetadata $metadata, string $segment): string
    {
        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) !== 1) {
            throw new \LogicException(\sprintf('"%s" is not a valid Doctrine association name.', $segment));
        }

        if (!$metadata->hasAssociation($segment)) {
            throw new \LogicException(\sprintf(
                '"%s" is not an association on "%s"; a traversal path\'s intermediate segments must be relationships.',
                $segment,
                $metadata->getName(),
            ));
        }

        return $segment;
    }

    /**
     * Asserts `$segment` names what a traversal path may end on, a Doctrine field or a
     * single-valued association that holds its foreign key, on `$metadata` and returns
     * it, validating the identifier first. An association leaf compares the id of the
     * entity it holds.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function assertLeaf(ClassMetadata $metadata, string $segment): string
    {
        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) !== 1) {
            throw new \LogicException(\sprintf('"%s" is not a valid Doctrine field name.', $segment));
        }

        if ($metadata->hasField($segment)) {
            return $segment;
        }

        if ($metadata->hasAssociation($segment) && $metadata->isSingleValuedAssociation($segment) && !$metadata->isAssociationInverseSide($segment)) {
            return $segment;
        }

        throw new \LogicException(\sprintf(
            '"%s" is not a field or a foreign-key association on "%s"; a traversal path\'s final segment must be an attribute, or an association whose id it compares.',
            $segment,
            $metadata->getName(),
        ));
    }


    /**
     * The association entity behind `$segment` on `$metadata` when it names a pivot
     * `belongsToMany` rather than a Doctrine association, from the declared `$relation`
     * the path walks there; null for an association, or a segment with no such relation.
     * A relation stored as the parent's collection of its association entity's rows
     * still reaches its members through those rows.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function pivotHop(ClassMetadata $metadata, string $segment, ?RelationInterface $relation): ?PivotAssociation
    {
        if ($this->pivotAssociation === null || !$relation instanceof BelongsToMany || !PivotAssociationResolver::readsRows($relation)) {
            return null;
        }

        /** @var class-string $class */
        $class = $metadata->getName();
        // The entity's own association of an inverse relation's name is another relation.
        if ($relation->isInverse() || !$metadata->hasAssociation($segment)) {
            return ($this->pivotAssociation)($relation, $class);
        }
        if (!$metadata->isCollectionValuedAssociation($segment)) {
            return null;
        }

        $pivot = ($this->pivotAssociation)($relation, $class);

        return $pivot !== null && $metadata->getAssociationTargetClass($segment) === $pivot->entityClass ? $pivot : null;
    }

    private function where(Where $filter, QueryBuilder $query, mixed $value, string $alias): QueryBuilder
    {
        $expected = $filter->deserialize !== null ? ($filter->deserialize)($value) : $value;
        $column = $this->pivotColumn($filter->column, $alias);
        $path = $this->path($column, $alias);
        $metadata = $alias === 'pivot' ? null : $this->metadataOfAlias($query, $alias);
        if (!$this->decodedLeaf && $metadata !== null && !$metadata->isIdentifierComposite && $metadata->getSingleIdentifierFieldName() === $column) {
            $expected = $this->storageIds($query, $alias, [$expected])[0];
        }

        $this->applyComparison($query, $query, $path, $filter->operator, $expected, $filter->key());

        return $query;
    }

    /**
     * Toggle ({@see WhereMatches}): `true` keeps the rows every child matches, `false`
     * every other row. The children need no value, so none is passed down. The `false`
     * side is the `CASE` form rather than `NOT`, so a child SQL evaluates as unknown
     * counts as not matching and its row falls under `false`.
     */
    private function whereMatches(QueryBuilder $query, WhereMatches $filter, mixed $value, string $alias): QueryBuilder
    {
        $wanted = $filter->matches($value, $this->sentKey);
        $parts = $this->childPredicates($query, $filter->children, null, $alias);
        $condition = \count($parts) === 1 ? $parts[0] : '(' . \implode(') AND (', $parts) . ')';

        return $query->andWhere($wanted
            ? \sprintf('(%s)', $condition)
            : \sprintf('CASE WHEN %s THEN 1 ELSE 0 END = 0', $condition));
    }

    /**
     * Column comparison ({@see WhereColumn}): the row's first column against its second,
     * or with a path, an `EXISTS` over the rows the path reaches and their types' scopes
     * admit, comparing the reached column with the row's first column.
     */
    private function whereColumn(QueryBuilder $query, WhereColumn $filter, string $alias): QueryBuilder
    {
        $own = $this->columnOf($query, $alias, $this->pivotColumn($filter->column, $alias));
        if ($filter->throughRelations() === null) {
            return $query->andWhere(\sprintf('%s %s %s', $own, $filter->operator, $this->columnOf($query, $alias, $this->pivotColumn($filter->otherColumn, $alias))));
        }

        $path = $filter->resolvedThrough();
        \assert($path !== null);
        $reached = $filter->atLeaf()->otherColumn;
        $sub = $this->existsSubquery(
            $query,
            $path->storageSegments(),
            function (QueryBuilder $sub, string $leafAlias) use ($filter, $reached, $own): void {
                $sub->andWhere(\sprintf('%s %s %s', $own, $filter->operator, $this->columnOf($sub, $leafAlias, $reached)));
            },
            $alias,
            true,
            \array_map(static fn(RelationHop $hop): RelationInterface => $hop->relation, $path->hops),
        );

        return $query->andWhere($query->expr()->exists($sub->getDQL()));
    }

    /**
     * The DQL reading `$column` of the entity `$alias` names: its path, or the id it holds
     * through `IDENTITY()` when it is a to-one association.
     */
    private function columnOf(QueryBuilder $query, string $alias, string $column): string
    {
        $path = $this->path($column, $alias);
        $metadata = $this->metadataOfAlias($query, $alias);

        return $metadata !== null && $metadata->hasAssociation($column) && $metadata->isSingleValuedAssociation($column)
            ? \sprintf('IDENTITY(%s)', $path)
            : $path;
    }

    /**
     * AND group ({@see WhereAll}): each child's predicate is combined with `AND`
     * under one composite `andWhere`. Every child re-enters {@see applyOn()} with
     * the **group's** value (fanned uniformly) and the SAME `$alias`, so a fixed
     * child ignores the value, a fanning child consumes it, and a nested group
     * re-enters this dispatch. An empty group adds no constraint (the AND identity).
     */
    private function whereAll(QueryBuilder $query, WhereAll $filter, mixed $value, string $alias): QueryBuilder
    {
        $parts = $this->childPredicates($query, $filter->children, $value, $alias);

        if ($parts === []) {
            return $query;
        }

        return $query->andWhere($query->expr()->andX(...$parts));
    }

    /**
     * OR group ({@see WhereAny}): each child's predicate is combined with `OR`
     * under one composite `andWhere` — so a value-carrying group is a multi-column
     * search (`filter[q]=foo` → `col1 LIKE foo OR col2 LIKE foo`) and a fixed-child
     * group a canned toggle. An empty group matches nothing (the OR identity),
     * mirroring the in-memory witness.
     */
    private function whereAny(QueryBuilder $query, WhereAny $filter, mixed $value, string $alias): QueryBuilder
    {
        $parts = $this->childPredicates($query, $filter->children, $value, $alias);

        if ($parts === []) {
            return $query->andWhere('1 = 0');
        }

        return $query->andWhere($query->expr()->orX(...$parts));
    }

    /**
     * Builds one predicate expression per child WITHOUT leaving it AND-ed onto the
     * query's WHERE, so the group can recombine the children with its own boolean
     * operator. Each child is applied through the SAME {@see applyOn()} dispatch a
     * top-level filter uses — so its DQL, its `like` semantics and its parameter
     * binding are byte-identical to a standalone application — then the WHERE parts
     * it added are captured and the WHERE is restored to its pre-child state. The
     * bound parameters are LEFT on the query (their count-derived placeholder names
     * stay unique across every child and any nested group), and the captured
     * expression strings reference them, so the recombined composite executes
     * correctly.
     *
     * @param list<FilterInterface> $children
     * @return list<string> the child predicate DQL expressions
     */
    private function childPredicates(QueryBuilder $query, array $children, mixed $value, string $alias): array
    {
        $parts = [];
        foreach ($children as $child) {
            $before = $this->whereParts($query);
            $this->applyOn($child, $query, $value, $alias);
            $after = $this->whereParts($query);

            $added = \array_slice($after, \count($before));

            // Restore the WHERE to exactly the parts present before this child (the
            // just-added parts are recombined by the group, not left AND-ed on).
            $query->resetDQLPart('where');
            if ($before !== []) {
                $query->andWhere(...$before);
            }

            $parts[] = match (\count($added)) {
                // A child that added no predicate (e.g. NOT IN () ) is a no-op → TRUE.
                0 => '1 = 1',
                1 => $added[0],
                // Several andWhere parts (e.g. a Range's two bounds) AND together as
                // one parenthesised predicate.
                default => '(' . \implode(' AND ', $added) . ')',
            };
        }

        return $parts;
    }

    /**
     * The current top-level WHERE expression as a flat list of its conjuncts' DQL
     * strings: the parts of the `Andx` a chain of `andWhere` builds, a single
     * non-`Andx` expression as a one-element list, or empty when there is no WHERE
     * yet. Each part is a DQL string or a `\Stringable` `Expr\*` node, normalised
     * to its DQL string so it recombines as a plain predicate.
     *
     * @return list<string>
     */
    private function whereParts(QueryBuilder $query): array
    {
        $where = $query->getDQLPart('where');

        if ($where === null) {
            return [];
        }

        $parts = $where instanceof Andx ? \array_values($where->getParts()) : [$where];

        return \array_map(
            static fn(mixed $part): string => $part instanceof \Stringable ? (string) $part : (\is_string($part) ? $part : ''),
            $parts,
        );
    }

    /**
     * Adds one comparison predicate (`$path <op> :param`, or the contains-`LIKE`
     * for `like`) — the predicate TEXT on `$predicateOn`, the placeholder name and
     * the bound value on `$bindOn`. Shared by the {@see Where} column filter (where
     * both are the same query) and the {@see WhereThrough} leaf (predicate on the
     * subquery, parameter on the OUTER query, which executes the embedded `EXISTS`),
     * so the two are byte-identical (same operator vocabulary, same `like` =
     * case-insensitive-contains, same binding) — only the resolved `$path` and the
     * split target differ. `$key` names the filter for the unknown-operator
     * diagnostic.
     */
    private function applyComparison(QueryBuilder $bindOn, QueryBuilder $predicateOn, string $path, string $operator, mixed $expected, string $key): void
    {
        // The three wildcard-LIKE operators differ only in where the `%` wildcard
        // wraps the (escaped) value — contains `%v%`, starts `v%`, ends `%v` —
        // mirroring the in-memory handler's stripos !== false / === 0 / str_ends_with.
        if ($operator === 'like') {
            $this->likeMatch($bindOn, $predicateOn, $path, $expected, '%', '%');

            return;
        }
        if ($operator === 'starts') {
            $this->likeMatch($bindOn, $predicateOn, $path, $expected, '', '%');

            return;
        }
        if ($operator === 'ends') {
            $this->likeMatch($bindOn, $predicateOn, $path, $expected, '%', '');

            return;
        }

        $dqlOperator = match ($operator) {
            '=', '==', '===' => '=',
            '!=', '<>' => '<>',
            '>', '>=', '<', '<=' => $operator,
            default => throw new \LogicException(\sprintf(
                'Filter "%s" declares operator "%s", which has no DQL equivalent.',
                $key,
                $operator,
            )),
        };

        // A value the column can't hold equals no row, and differs from every set one.
        if (($dqlOperator === '=' || $dqlOperator === '<>') && $this->cannotHold($predicateOn, $path, $expected)) {
            $predicateOn->andWhere($dqlOperator === '<>' ? \sprintf('%s IS NOT NULL', $path) : '1 = 0');

            return;
        }

        if (($dqlOperator === '=' || $dqlOperator === '<>') && $this->caseForms($predicateOn, $bindOn, $path, $dqlOperator, $expected)) {
            return;
        }

        $placeholder = $this->placeholder($bindOn);

        $predicateOn->andWhere(\sprintf('%s %s :%s', $path, $dqlOperator, $placeholder));
        $bindOn->setParameter($placeholder, ...$this->parameter($predicateOn, $path, $expected));
    }

    /**
     * Compares a uuid-like `$expected` with the column at `$path` in each case a text
     * column may keep it in, binding every form rather than lowering the column so an
     * index still serves the query. False, adding nothing, when `$expected` is no uuid or
     * the column doesn't keep it as text ({@see setForms()}).
     */
    private function caseForms(QueryBuilder $predicateOn, QueryBuilder $bindOn, string $path, string $dqlOperator, mixed $expected): bool
    {
        if (!\is_string($expected) || !StoredIdForms::isUuidLike($expected)) {
            return false;
        }
        [$alias, $field] = \explode('.', $path, 2);
        $metadata = $this->metadataOfAlias($predicateOn, $alias);
        $forms = $this->setForms($predicateOn, $metadata, $field, [$expected]);
        if (\count($forms) < 2) {
            return false;
        }

        $placeholder = $this->placeholder($bindOn);
        $predicateOn->andWhere(\sprintf('%s %s (:%s)', $path, $dqlOperator === '<>' ? 'NOT IN' : 'IN', $placeholder));
        $bindOn->setParameter($placeholder, ...$this->listParameter($predicateOn, $metadata, $field, $forms));

        return true;
    }

    /**
     * Wildcard-`LIKE` match, mirroring the in-memory handler's `stripos` family:
     * the value's `%`/`_` are literal (escaped with `!`), matching folds ASCII case
     * on both sides (`LOWER()` in DQL + `strtolower` on the bound value, so the
     * result does not depend on the platform's `LIKE` collation), and a non-string
     * value matches nothing — the in-memory comparison requires two strings. The
     * `$prefix`/`$suffix` wrap the escaped value with the SQL `%` wildcard for the
     * three string strategies: contains (`%v%`, the `like` operator → in-memory
     * `stripos !== false`), starts-with (`v%`, `starts` → `stripos === 0`), and
     * ends-with (`%v`, `ends` → `str_ends_with`).
     */
    private function likeMatch(QueryBuilder $bindOn, QueryBuilder $predicateOn, string $path, mixed $expected, string $prefix, string $suffix): void
    {
        if (!\is_string($expected)) {
            $predicateOn->andWhere('1 = 0');

            return;
        }

        $placeholder = $this->placeholder($bindOn);
        $escaped = \str_replace(['!', '%', '_'], ['!!', '!%', '!_'], \strtolower($expected));

        $predicateOn->andWhere(\sprintf("LOWER(%s) LIKE :%s ESCAPE '!'", $path, $placeholder));
        $bindOn->setParameter($placeholder, $prefix . $escaped . $suffix);
    }

    /**
     * Inclusive range predicate ({@see Range}, and {@see \haddowg\JsonApi\Resource\Filter\DateRange}
     * which extends it): the structured value carries an optional `min` and/or `max`
     * bound (the nested `filter[<key>][min]`/`[max]` query Symfony parses into an
     * array). Each present, non-blank bound is coerced through the filter's
     * deserializer (numeric for `Range`, ISO-8601 → `\DateTimeImmutable` for
     * `DateRange`) and bound as a parameter on a `>=`/`<=` predicate added to the
     * SAME primary query — so an open-ended range works (`min` alone is a `>=`,
     * `max` alone a `<=`, neither a no-op) and the whole filter is ONE query with no
     * join, no subquery and no relation load, mirroring the in-memory
     * `ArrayFilterHandler::range()`. A blank/absent bound is treated as absent,
     * byte-for-byte with the in-memory `bound()`, so `filter[<key>][max]=` is a no-op.
     *
     * A {@see DateRange} bound that is shape-valid ISO-8601 but calendar-invalid
     * (`1997-13-99` — passes the lenient shape `Pattern` but not `\DateTimeImmutable`)
     * does not coerce to a `\DateTimeInterface`; the {@see \haddowg\JsonApiBundle\Validation\FilterValueValidator}
     * rejects it as a clean `400` pre-provider, but when that validation is absent
     * this handler **skips** the bound rather than binding a raw non-date string as a
     * datetime parameter — which would compare lexically on a loose driver (SQLite)
     * and raise a driver error (a `500`) on a strict one (PostgreSQL `timestamp`),
     * each diverging from the in-memory witness. So both providers degrade identically.
     */
    private function range(QueryBuilder $query, Range $filter, mixed $value, string $alias): QueryBuilder
    {
        $path = $this->path($this->pivotColumn($filter->column, $alias), $alias);
        $bounds = \is_array($value) ? $value : [];
        $min = $this->bound($filter, $bounds, 'min');
        $max = $this->bound($filter, $bounds, 'max');

        if ($min !== null) {
            $placeholder = $this->placeholder($query);
            $query->andWhere(\sprintf('%s >= :%s', $path, $placeholder))->setParameter($placeholder, ...$this->parameter($query, $path, $min));
        }

        if ($max !== null) {
            $placeholder = $this->placeholder($query);
            $query->andWhere(\sprintf('%s <= :%s', $path, $placeholder))->setParameter($placeholder, ...$this->parameter($query, $path, $max));
        }

        return $query;
    }

    /**
     * Extracts and coerces one range bound: the deserialized bound value, or `null`
     * when the bound is absent or blank (`''`) — so an open-ended range works and a
     * blank bound is a no-op, byte-for-byte with the in-memory
     * {@see \haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterHandler::bound()}.
     *
     * For a {@see DateRange} a coercion that did not yield a `\DateTimeInterface`
     * (a shape-valid but unparseable ISO-8601 string such as `1997-13-99`) is also
     * treated as absent, so a non-date string is never bound as a datetime
     * parameter — see {@see range()}.
     *
     * @param array<array-key, mixed> $bounds
     */
    private function bound(Range $filter, array $bounds, string $key): mixed
    {
        if (!\array_key_exists($key, $bounds)) {
            return null;
        }

        /** @var mixed $value */
        $value = $bounds[$key];
        if ($value === null || $value === '') {
            return null;
        }

        $value = $filter->deserialize !== null ? ($filter->deserialize)($value) : $value;

        if ($filter instanceof DateRange && !$value instanceof \DateTimeInterface) {
            return null;
        }

        return $value;
    }

    /**
     * @param list<mixed> $values
     */
    private function whereIn(QueryBuilder $query, string $column, array $values, bool $negate, string $alias): QueryBuilder
    {
        $path = $this->path($column, $alias);

        if ($values === []) {
            // in_array(x, []) is always false: IN () matches nothing, NOT IN ()
            // matches everything (a no-op).
            return $negate ? $query : $query->andWhere('1 = 0');
        }

        $placeholder = $this->placeholder($query);
        [$alias, $field] = \explode('.', $path, 2);
        $metadata = $this->metadataOfAlias($query, $alias);

        return $query
            ->andWhere(\sprintf('%s %s (:%s)', $path, $negate ? 'NOT IN' : 'IN', $placeholder))
            ->setParameter($placeholder, ...$this->listParameter($query, $metadata, $field, $this->setForms($query, $metadata, $field, $values)));
    }

    /**
     * The values compared with `$field` of `$metadata`, with each uuid-like string in both
     * cases when the column keeps it as text, and every other value as it is. A column
     * stored in another form, such as a Symfony `uuid` or a `guid` in a native uuid column,
     * reads every case as one value already, so its values are left alone.
     *
     * @param ClassMetadata<object>|null $metadata
     * @param list<mixed>                $values
     *
     * @return list<mixed>
     */
    private function setForms(QueryBuilder $query, ?ClassMetadata $metadata, string $field, array $values): array
    {
        if (\array_filter($values, static fn(mixed $value): bool => \is_string($value) && StoredIdForms::isUuidLike($value)) === []) {
            return $values;
        }
        if ($metadata !== null) {
            $ids = new DoctrineIdentifiers($query->getEntityManager());
            $target = $this->associationTarget($query, $metadata, $field);
            $name = $target === null && $metadata->hasField($field) ? $metadata->getTypeOfField($field) : null;
            $type = $target !== null ? $ids->type($target) : ($name !== null && Type::hasType($name) ? Type::getType($name) : null);
            if (($target !== null || $name !== null) && !$ids->storesAsText($type)) {
                return $values;
            }
        }

        $forms = [];
        foreach ($values as $value) {
            \array_push($forms, ...(\is_string($value) && StoredIdForms::isUuidLike($value) ? StoredIdForms::forms(null, [$value]) : [$value]));
        }

        return $forms;
    }

    /**
     * Keys compared with the id of `$metadata`'s entity, with each uuid-like string in
     * both cases when the id is stored as text, and every other key as it is.
     *
     * @param ClassMetadata<object> $metadata
     * @param list<mixed>           $keys
     *
     * @return list<mixed>
     */
    private function keyForms(DoctrineIdentifiers $ids, ClassMetadata $metadata, array $keys): array
    {
        if (!$ids->storesAsText($ids->type($metadata))) {
            return $keys;
        }

        $forms = [];
        foreach ($keys as $key) {
            \array_push($forms, ...(\is_string($key) && StoredIdForms::isUuidLike($key) ? StoredIdForms::forms(null, [$key]) : [$key]));
        }

        return $forms;
    }

    /**
     * The field an id filter declaring `$column` compares on the entity at `$alias`: the
     * entity's identifier when it maps no such field ({@see DoctrineIdentifiers::idField()}).
     */
    private function idColumn(QueryBuilder $query, string $column, string $alias): string
    {
        $metadata = $alias === 'pivot' ? null : $this->metadataOfAlias($query, $alias);

        return $metadata === null ? $column : DoctrineIdentifiers::idField($metadata, $column);
    }

    /**
     * Wire ids compared with the id of the entity at `$alias`, each decoded through the
     * id encoder of the type the filters run against, the one its paths name, so an
     * entity several types serve decodes with the right one. A value the encoder can't
     * decode, or any value when the type has no encoder, is compared as sent.
     *
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    private function storageIds(QueryBuilder $query, string $alias, array $values): array
    {
        if ($this->decodedLeaf) {
            return $values;
        }

        $metadata = $this->encoderFor !== null ? $this->metadataOfAlias($query, $alias) : null;

        $type = $alias === 'pivot' ? null : $this->paths?->type();

        return $metadata === null ? $values : $this->decodedIds($metadata, $type === null ? [] : [$type], $values);
    }

    /**
     * `$values` decoded through the encoder {@see DoctrineTargetEncoders} picks for
     * `$metadata`'s entity among the `$named` types. A value the encoder can't decode is
     * compared as sent.
     *
     * @param ClassMetadata<object> $metadata
     * @param list<string>          $named
     * @param list<mixed>           $values
     *
     * @return list<mixed>
     */
    private function decodedIds(ClassMetadata $metadata, array $named, array $values): array
    {
        if ($this->encoderFor === null) {
            return $values;
        }

        /** @var class-string $class */
        $class = $metadata->getName();
        $encoder = ($this->encoderFor)($class, $named);
        if ($encoder === null) {
            return $values;
        }

        return \array_map(static fn(mixed $value): mixed => \is_string($value) ? $encoder->decode($value) ?? $value : $value, $values);
    }

    /**
     * The members a set filter queries for: a declared list reads its value through
     * core's `ListValue::members()`, so an array-only list keeps a delimiter inside a
     * member; any other set filter splits leniently through {@see toList()}. A `WhereIn`
     * or `WhereNotIn` then maps them through its `deserializeUsing()`.
     *
     * @return list<mixed>
     */
    private function members(WhereIn|WhereNotIn|WhereIdIn|WhereIdNotIn $filter, mixed $value): array
    {
        $members = $filter->list?->members($value) ?? $this->toList($value, $filter->delimiter);

        return $filter instanceof WhereIn || $filter instanceof WhereNotIn ? $filter->comparedValues($members) : $members;
    }

    /**
     * Splits the request value the same way the in-memory handler does: arrays
     * pass through, strings split on the filter's delimiter (default `,`) with
     * each element trimmed, anything else becomes a single-element list.
     *
     * @return list<mixed>
     */
    private function toList(mixed $value, ?string $delimiter): array
    {
        if (\is_array($value)) {
            return \array_values($value);
        }

        if (\is_string($value)) {
            $separator = $delimiter !== null && $delimiter !== '' ? $delimiter : ',';

            // Only spaces and tabs pad a member; a newline stays part of it.
            return \array_values(\array_map(static fn(string $member): string => \trim($member, " \t"), \explode($separator, $value)));
        }

        return [$value];
    }

    /**
     * Strips a single leading `pivot.` from a declared column WHEN AND ONLY WHEN the
     * filter is applying on the `pivot` join alias — the author-declared pivot-filter
     * convention: a filter whose column is `pivot.position` is routed
     * (by the {@see \haddowg\JsonApiBundle\DataProvider\RelationCriteriaFactory} aliasOf
     * map) to the `pivot` alias, where the real association-entity column is `position`.
     * Without this strip {@see path()} would build `pivot.pivot.position`. Only the
     * leading `pivot.` segment is removed, so an embeddable pivot column
     * (`pivot.meta.x`) yields `meta.x`. On every other alias (the root, the count's
     * `related` join) the column passes through unchanged, so each non-pivot path stays
     * byte-identical.
     */
    private function pivotColumn(string $column, string $alias): string
    {
        return $alias === 'pivot' && \str_starts_with($column, 'pivot.')
            ? \substr($column, \strlen('pivot.'))
            : $column;
    }

    /**
     * The DQL path for a declared column on `$alias` (the query root by default,
     * the join alias on the pivot path), validated as an identifier path (dots
     * allowed for embedded fields) so a declaration typo fails loudly rather than
     * reaching the DQL parser interpolated.
     */
    private function path(string $column, string $alias): string
    {
        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/', $column) !== 1) {
            throw new \LogicException(\sprintf('"%s" is not a valid Doctrine field path.', $column));
        }

        if ($this->idLeaf !== null && $this->idLeaf[0] === $alias && $this->idLeaf[1] === $column) {
            $column = $this->idLeaf[2];
        }

        return $alias . '.' . $column;
    }

    /**
     * The value and DBAL type to bind `$value` with when it is compared against the
     * column at `$path` (`alias.field`), read from the metadata of the entity `alias`
     * names on `$query`: a date-time from {@see NaiveDateTimeStorage::parameter()}, a
     * value of a binary-bound column (a `uuid` on a platform without a native UUID
     * type) in its database form, and an association's value as the id of the entity
     * it holds. Anything else, or a value whose column cannot be resolved, binds
     * unchanged.
     *
     * @return array{mixed, \Doctrine\DBAL\ArrayParameterType|ParameterType|int|string|null}
     */
    private function parameter(QueryBuilder $query, string $path, mixed $value): array
    {
        [$alias, $field] = \explode('.', $path, 2);
        $metadata = $this->metadataOfAlias($query, $alias);
        if ($metadata === null) {
            return [$value, null];
        }

        if ($value instanceof \DateTimeInterface) {
            return $metadata->hasField($field) ? $this->dateParameter($value, $metadata->getTypeOfField($field)) : [$value, null];
        }

        $target = $this->associationTarget($query, $metadata, $field);
        if ($target !== null) {
            $ids = new DoctrineIdentifiers($query->getEntityManager());
            $type = $ids->type($target);

            return [$ids->toDatabase($target, $value), $type?->getBindingType()];
        }

        $type = $this->keyType($metadata, $field);
        if ($type === null) {
            return [$value, null];
        }

        $database = DoctrineIdentifiers::databaseForm($type, $query->getEntityManager()->getConnection()->getDatabasePlatform(), $value);

        return $database === null ? [$value, null] : [$database, $type->getBindingType()];
    }

    /**
     * Whether `$value` is no value the column at `$path` can hold: its type is one
     * {@see keyType()} converts, and converts it neither way, as a malformed `guid` on a
     * platform with a native uuid column, which would refuse it with an error.
     */
    private function cannotHold(QueryBuilder $query, string $path, mixed $value): bool
    {
        if ($value === null || $value instanceof \DateTimeInterface) {
            return false;
        }

        [$alias, $field] = \explode('.', $path, 2);
        $metadata = $this->metadataOfAlias($query, $alias);
        $type = $metadata === null || $metadata->hasAssociation($field) ? null : $this->keyType($metadata, $field);

        return $type !== null && DoctrineIdentifiers::databaseForm($type, $query->getEntityManager()->getConnection()->getDatabasePlatform(), $value) === null;
    }

    /**
     * A date bound to a column of DBAL type `$type`: a date-time as
     * {@see NaiveDateTimeStorage::parameter()} stores it, and a date or time of any other
     * date type with that type, in the PHP class it converts.
     *
     * @return array{mixed, ?string}
     */
    private function dateParameter(mixed $value, ?string $type): array
    {
        [$bound, $typeName] = $this->dates->parameter($value, $type);
        if ($typeName !== null || !$bound instanceof \DateTimeInterface || $type === null || !\str_contains($type, 'time') && !\str_contains($type, 'date')) {
            return [$bound, $typeName];
        }

        return [\str_ends_with($type, '_immutable') ? \DateTimeImmutable::createFromInterface($bound) : \DateTime::createFromInterface($bound), $type];
    }

    /**
     * The values and DBAL array type to bind a list compared against `$field` of
     * `$metadata` with, each converted as {@see parameter()} converts one. A value the
     * column's type cannot convert is dropped, since it can match no row.
     *
     * @param ClassMetadata<object>|null $metadata
     * @param list<mixed>                $values
     *
     * @return array{mixed, \Doctrine\DBAL\ArrayParameterType|ParameterType|int|string|null}
     */
    private function listParameter(QueryBuilder $query, ?ClassMetadata $metadata, string $field, array $values): array
    {
        if ($metadata === null) {
            return [$values, null];
        }

        // A date filter's members bind as the column's date type converts them.
        if ($metadata->hasField($field) && \array_filter($values, static fn(mixed $value): bool => $value instanceof \DateTimeInterface) !== []) {
            $platform = $query->getEntityManager()->getConnection()->getDatabasePlatform();
            $converted = [];
            foreach ($values as $value) {
                [$bound, $typeName] = $this->dateParameter($value, $metadata->getTypeOfField($field));
                $converted[] = $typeName === null ? $bound : Type::getType($typeName)->convertToDatabaseValue($bound, $platform);
            }

            return [$converted, \Doctrine\DBAL\ArrayParameterType::STRING];
        }

        $ids = new DoctrineIdentifiers($query->getEntityManager());
        $target = $this->associationTarget($query, $metadata, $field);
        $type = $target !== null ? $ids->type($target) : $this->keyType($metadata, $field);
        if ($type === null) {
            return [$values, null];
        }

        $platform = $query->getEntityManager()->getConnection()->getDatabasePlatform();
        $converted = [];
        foreach ($values as $value) {
            if ($target !== null) {
                $database = $ids->toDatabase($target, $value);
            } else {
                $database = DoctrineIdentifiers::databaseForm($type, $platform, $value);
            }
            if ($database !== null) {
                $converted[] = $database;
            }
        }

        /** @var \Doctrine\DBAL\ArrayParameterType|int $listType */
        $listType = DoctrineIdentifiers::listType($type);

        return [$converted, $listType];
    }

    /**
     * The metadata of the entity a single-valued association `$field` holds, or null
     * when `$field` is not one.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return ClassMetadata<object>|null
     */
    private function associationTarget(QueryBuilder $query, ClassMetadata $metadata, string $field): ?ClassMetadata
    {
        return $metadata->hasAssociation($field) && $metadata->isSingleValuedAssociation($field)
            ? $query->getEntityManager()->getClassMetadata($metadata->getAssociationTargetClass($field))
            : null;
    }

    /**
     * The Doctrine type of `$field` when a value compared with it must be converted to
     * its database form first: a Symfony UID type, which stores a UUID or ULID as bytes
     * on a platform with no native UUID type, a `guid`, which a native uuid column refuses
     * malformed, an integer, which PostgreSQL refuses a non-integer for, any type the
     * driver binds as binary, and any type DBAL doesn't ship, such
     * as one holding a value object, whose database form only the type knows.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function keyType(ClassMetadata $metadata, string $field): ?Type
    {
        $name = $metadata->hasField($field) ? $metadata->getTypeOfField($field) : null;
        if ($name === null || !Type::hasType($name)) {
            return null;
        }

        $type = Type::getType($name);

        return $type instanceof \Symfony\Bridge\Doctrine\Types\AbstractUidType
            || $type instanceof GuidType
            || $type instanceof IntegerType || $type instanceof SmallIntType || $type instanceof BigIntType
            || \in_array($type->getBindingType(), [ParameterType::BINARY, ParameterType::LARGE_OBJECT], true)
            || !\str_starts_with($type::class, 'Doctrine\\DBAL\\Types\\')
            ? $type : null;
    }

    /**
     * The metadata of the entity `$alias` names on `$query`: a `FROM` root, an entity
     * joined by class, or the target of an association joined off another alias.
     *
     * @return ClassMetadata<object>|null
     */
    private function metadataOfAlias(QueryBuilder $query, string $alias): ?ClassMetadata
    {
        $entityManager = $query->getEntityManager();

        /** @var list<\Doctrine\ORM\Query\Expr\From> $froms */
        $froms = $query->getDQLPart('from');
        foreach ($froms as $from) {
            if ($from->getAlias() === $alias) {
                return $entityManager->getClassMetadata($from->getFrom());
            }
        }

        /** @var array<string, list<\Doctrine\ORM\Query\Expr\Join>> $joinsByRoot */
        $joinsByRoot = $query->getDQLPart('join');
        foreach ($joinsByRoot as $joins) {
            foreach ($joins as $join) {
                if ($join->getAlias() !== $alias) {
                    continue;
                }

                $target = $join->getJoin();
                if (!\str_contains($target, '.')) {
                    return \class_exists($target) ? $entityManager->getClassMetadata($target) : null;
                }

                [$parentAlias, $association] = \explode('.', $target, 2);
                $parent = $parentAlias === $alias ? null : $this->metadataOfAlias($query, $parentAlias);

                return $parent !== null && $parent->hasAssociation($association)
                    ? $entityManager->getClassMetadata($parent->getAssociationTargetClass($association))
                    : null;
            }
        }

        return null;
    }

    private function rootAlias(QueryBuilder $query): string
    {
        return $query->getRootAliases()[0]
            ?? throw new \LogicException('The QueryBuilder has no root alias to filter on.');
    }

    /**
     * A collision-free parameter placeholder: one filter may bind several
     * parameters across a query, so derive the name from the running count.
     */
    private function placeholder(QueryBuilder $query): string
    {
        return $this->placeholderStem . \count($query->getParameters());
    }
}
