<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Pagination\PartitionablePaginatorInterface;
use haddowg\JsonApi\Pagination\WindowInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\DefaultSortedRelationInterface;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\PositionedRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\FilterFamilyInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;
use haddowg\JsonApi\Resource\Filter\HasDefaultValue;
use haddowg\JsonApi\Resource\Filter\RelationFilters;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereGroup;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Resource\Filter\WhereNotIn;
use haddowg\JsonApi\Resource\Filter\WhereNotNull;
use haddowg\JsonApi\Resource\Filter\WhereNull;
use haddowg\JsonApi\Resource\Filter\WhereSet;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Filter\WhereThroughIn;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Resource\Sort\SortMatcher;
use haddowg\JsonApi\Resource\Through\ReachesThrough;
use haddowg\JsonApi\Resource\Through\RelationPath;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\DataProvider\Doctrine\Filter\WhereHasMatching;

/**
 * Owns, once, the related-collection query-assembly the related endpoint
 * ({@see \haddowg\JsonApiBundle\Operation\CrudOperationHandler::fetchRelated()})
 * and its include/linkage twin
 * ({@see RelationshipWindowBatcher}) had each duplicated: the per-relation
 * paginator chain and the resource⊕relation (⊕pivot) filter/sort vocabulary merge
 * that rides a {@see CollectionCriteria}.
 *
 * A stateless collaborator — it holds no state and reads everything off its
 * arguments, so a single shared instance serves every relation of every request.
 * It does not execute the criteria (the provider's
 * {@see DataProviderInterface::fetchRelatedCollection()} still owns that) and it
 * does not touch the PRIMARY-collection path, whose 2-tier paginator chain
 * (`resource -> server default`, no relation) and relation-free criteria are a
 * different shape.
 */
final class RelationCriteriaFactory
{
    /**
     * The column prefix that marks a relation filter as targeting the pivot join
     * alias: a declared filter whose `column` starts with `pivot.` (e.g.
     * `pivot.position`) is routed to the `pivot` alias with the prefix stripped
     * ({@see \haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineFilterHandler}
     * strips the leading segment on that alias); any other column targets the root
     * (the related entity).
     */
    private const string PIVOT_PREFIX = 'pivot.';

    /**
     * @param RelatedReadRouter|null $readRouter narrows the rows an in-memory filter walk reaches through a relation to those its provider admits
     */
    public function __construct(
        private readonly ?RelatedReadRouter $readRouter = null,
    ) {}

    /**
     * The per-relation paginator for a related to-many collection: the relation's
     * own paginator, else the related resource's, else the server default — the
     * 3-tier chain both the related endpoint and the windowing batcher resolve
     * (`relation -> related resource -> server default`). The related resource is
     * `null` for a polymorphic to-many (no single related type, so no
     * related-resource paginator); the chain then collapses to
     * `relation -> server default`.
     *
     * Each level's `pagination()` is the single source of truth and
     * receives the already-resolved fallback (the level below it), so a `null`
     * return now means *no pagination* rather than "inherit the default". The
     * fallback is composed bottom-up: the related resource resolves against the
     * server default (`$relatedResource->pagination($serverDefault)`), and that
     * resolved value is fed into `$relation->pagination($fallback)` — where the
     * relation's explicit `withoutPagination()` returns `null` regardless of the
     * fallback (the opt-out short-circuits before the `?? $fallback`, core C6). A
     * polymorphic to-many has no related resource, so the relation's fallback is
     * the server default directly.
     */
    public function paginatorFor(RelationInterface $relation, ?AbstractResource $relatedResource, Server $server): ?PaginatorInterface
    {
        return self::resolvePaginator($relation, $relatedResource, $server->defaultPaginator());
    }

    /**
     * The chain {@see paginatorFor()} resolves, against an already-resolved server
     * default. The OpenAPI metadata projects related-collection page schemas through
     * it so the document states the paginator the endpoint serves.
     */
    public static function resolvePaginator(RelationInterface $relation, ?AbstractResource $relatedResource, ?PaginatorInterface $serverDefault): ?PaginatorInterface
    {
        $fallback = $relatedResource?->pagination($serverDefault) ?? $serverDefault;
        $paginator = $relation->pagination($fallback);

        // Partitioned pages belong to the collection endpoint, so a relation never inherits its keys.
        return $paginator instanceof PartitionablePaginatorInterface && $paginator->partitionKeys() !== []
            ? $paginator->partitionableBy()
            : $paginator;
    }

    /**
     * Assembles the {@see CollectionCriteria} for a related to-many collection,
     * resolving the requested `filter[…]`/`sort` against the related resource's
     * vocabulary *merged* with the relation's own scoped
     * {@see RelationInterface::filters()}/{@see RelationInterface::sorts()} — extra
     * filters/sorts a relation declares for this ONE relationship endpoint (core
     * docs/relations.md), never reachable on the primary `/{relatedType}` collection — plus
     * the auto-derived pivot SORT vocabulary ({@see PivotFields::sortsFor()}) when
     * `$includePivotFields`.
     *
     * Pivot FILTERS are author-declared: an app declares each pivot
     * filter in {@see RelationInterface::filters()} as a normal core filter whose
     * `column` is `pivot.`-prefixed. Those filters merge on every path, so the boundary
     * is preserved by `$includePivotFields`: when false (the in-memory provider and the
     * include/count Doctrine paths) every `pivot.`-columned filter is STRIPPED from the
     * merge — so a pivot key stays unrecognised in-memory (`400`) and never routes a
     * `pivot.`-column to the wrong root on the include/count paths; when true (the
     * Doctrine related endpoint) they ride through, the field value cast auto-attached
     * by the stripped column and the key routed to the `pivot` alias via `aliasOf`.
     *
     * On a key clash the relation wins over the related resource, preserving the merge
     * order `[...resourceFilters, ...relationFilters]`. Filters and sorts merge through
     * core's {@see FilterMatcher::merge()} and {@see SortMatcher::merge()}, which keep a
     * family beside an exact filter or sort sharing its key.
     * `defaultSort` is the relation's default read order ({@see defaultOrder()}); the
     * merged vocabulary rides the criteria so both providers' existing handlers apply
     * it unchanged.
     *
     * The related endpoint passes the operation's query parameters + request window
     * + `includePivotFields: $pivot`; the windowing batcher passes its synthetic
     * page-1 query parameters + page-1 window + `includePivotFields: false`
     * (includes never pivot).
     *
     * `$wantsCount` rides onto the criteria: only the related endpoint passes
     * `true` (the relation's paginator opted in via `withCount()`, or the client
     * asked `?withCount=_self_` under a countable() relation); the include/linkage/
     * count batchers leave the default `false`, so those paths stay count-free (their
     * relationship-object totals come from the separate RelationCountInterface seam).
     *
     * `$request` rides onto the criteria too, so a sort or filter family in the
     * merged vocabulary can resolve a requested key.
     *
     * `$pivotSorts` adds the pivot sorts, routed to the `pivot` alias, without the
     * pivot filters: a path that reads a pivot relation through the provider's pivot
     * query but takes no pivot filter (the Relationship Queries window) still sorts by
     * a pivot field, its default order included.
     *
     * `$resources` lets a traversal filter's path resolve against the related type, so a
     * path ending on a relationship compares the related resource's id. `$parentType`, the
     * type declaring the relation, is one of the types a filter's path may name.
     */
    public function criteriaFor(
        QueryParameters $queryParameters,
        ?AbstractResource $relatedResource,
        RelationInterface $relation,
        ?WindowInterface $window,
        bool $includePivotFields,
        bool $wantsCount = false,
        ?JsonApiRequestInterface $request = null,
        bool $pivotSorts = false,
        ?SerializerResolverInterface $resources = null,
        ?string $parentType = null,
    ): CollectionCriteria {
        $relationFilters = $includePivotFields
            ? $this->withPivotCasts($relation, $parentType)
            : $this->withoutPivotFilters($relation->allFilters());
        $filters = $this->mergeFilters($this->relatedFilters($relatedResource, $relation), $relationFilters);

        return new CollectionCriteria(
            $queryParameters,
            $filters,
            SortMatcher::merge(
                $relatedResource?->allSorts() ?? [],
                self::readableSorts(self::relationSorts($relation, $relatedResource), $includePivotFields || $pivotSorts),
                $includePivotFields || $pivotSorts ? PivotFields::sortsFor($relation) : [],
            ),
            $window,
            $this->defaultOrder($relation, $relatedResource, $includePivotFields || $pivotSorts),
            // Route every pivot directive key to the `pivot` join alias the Doctrine
            // pivot query joins the association entity under
            // ({@see \haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineDataProvider::pivotQuery()}
            // — the literal alias 'pivot'); every related key resolves to the root.
            // Empty off the pivot path, so the alias-aware applier is inert there and
            // for the in-memory provider.
            match (true) {
                $includePivotFields => $this->pivotAliases($relation, $filters, $queryParameters, $request),
                $pivotSorts => $this->pivotSortAliases($relation),
                default => [],
            },
            // Whether the provider should run the COUNT for this related fetch:
            // the related endpoint passes `true` only when the relation's own paginator
            // opted in via withCount() OR the client asked `?withCount=_self_` under a
            // countable() relation (the handler 400s an un-countable `_self_` first).
            // The include/linkage/count batchers leave it `false` — those paths stay
            // count-free (their relationship-object totals ride the separate
            // RelationCountInterface seam).
            wantsCount: $wantsCount,
            request: $request,
            paths: $resources !== null ? FilterPaths::of($resources, $relatedResource, $parentType, $this->readRouter?->admissionFor($resources), $relation, $this->readRouter?->pivotRows(), $this->readRouter?->morphAdmissionFor($resources), $this->readRouter?->foreignKeyReaderFor($resources)) : null,
        );
    }

    /**
     * The criteria an include or linkage read of a to-many runs when nothing is
     * requested for it: no requested filter and no window, only the filter defaults the
     * related endpoint folds in, the relation's default read order and the sort
     * vocabulary it is checked against. The members are then the ones the relation's
     * endpoints serve, in the order they serve them. `$pivotSorts` is whether the
     * provider reads the relation through its pivot query. `$resources` resolves a filter
     * default's path against the related type, so it applies the related types' scopes
     * along it as the related endpoint does.
     */
    public function linkageFor(?AbstractResource $relatedResource, RelationInterface $relation, JsonApiRequestInterface $request, bool $pivotSorts = false, ?SerializerResolverInterface $resources = null, ?string $parentType = null): CollectionCriteria
    {
        return new CollectionCriteria(
            new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: $request->getPagination()),
            filters: $this->linkageFilters($relatedResource, $relation),
            sorts: SortMatcher::merge($relatedResource?->allSorts() ?? [], self::readableSorts(self::relationSorts($relation, $relatedResource), $pivotSorts), $pivotSorts ? PivotFields::sortsFor($relation) : []),
            defaultSort: $this->defaultOrder($relation, $relatedResource, $pivotSorts),
            aliasOf: $pivotSorts ? $this->pivotSortAliases($relation) : [],
            request: $request,
            paths: $resources !== null ? FilterPaths::of($resources, $relatedResource, $parentType, $this->readRouter?->admissionFor($resources), $relation, $this->readRouter?->pivotRows(), $this->readRouter?->morphAdmissionFor($resources), $this->readRouter?->foreignKeyReaderFor($resources)) : null,
        );
    }

    /**
     * Whether a to-many's related endpoint folds a filter default into its read, so its
     * members are not simply the ones the model holds.
     */
    public function hasFilterDefaults(?AbstractResource $relatedResource, RelationInterface $relation): bool
    {
        if (!$relation->isToMany()) {
            return false;
        }

        foreach ($this->linkageFilters($relatedResource, $relation) as $filter) {
            if ($filter instanceof HasDefaultValue && $filter->hasDefault()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a to-many renders its members in a declared order: its own default, or
     * the related type's. An unordered relation keeps the order its storage returns.
     */
    public function isOrdered(?AbstractResource $relatedResource, RelationInterface $relation): bool
    {
        return $relation->isToMany() && $this->defaultOrder($relation, $relatedResource, false) !== [];
    }

    /**
     * The order a relation's members are read in when no sort is requested: the
     * relation's own default, else its position order, else the related type's, as
     * core's {@see \haddowg\JsonApi\Resource\Sort\RelationSorts::defaultFor()} resolves it.
     * On the pivot path a directive naming a pivot field takes the pivot sort, so it
     * orders by the field's stored column on the pivot alias.
     *
     * @return list<SortDirective>
     */
    private function defaultOrder(RelationInterface $relation, ?AbstractResource $relatedResource, bool $pivot): array
    {
        $own = $relation instanceof DefaultSortedRelationInterface ? $relation->defaultSort() : [];
        if ($own === [] && ($position = self::positionSort($relation, $relatedResource)) !== null) {
            $own = [new SortDirective($position, false)];
        }
        if ($own === [] || !$relation->isToMany()) {
            return $relatedResource?->defaultSort() ?? [];
        }

        if (!$pivot) {
            return \array_values(\array_filter($own, static fn(SortDirective $directive): bool => !self::readsPivotRow($directive->sort)));
        }

        $pivotSorts = [];
        foreach (PivotFields::sortsFor($relation) as $sort) {
            $pivotSorts[$sort->key()] = $sort;
        }

        return \array_map(
            static fn(SortDirective $directive): SortDirective => isset($pivotSorts[$directive->sort->key()])
                ? new SortDirective($pivotSorts[$directive->sort->key()], $directive->descending)
                : $directive,
            $own,
        );
    }

    /**
     * The sort a positioned relation reads its members by: ascending by its position
     * field's stored column, a pivot field's or the related type's, or `null` when it
     * isn't positioned.
     */
    public static function positionSort(RelationInterface $relation, ?AbstractResource $relatedResource): ?SortByField
    {
        $position = $relation instanceof PositionedRelationInterface ? $relation->positionField() : null;
        if ($position === null) {
            return null;
        }

        $field = $relation instanceof PivotRelationInterface ? $relation->pivotField($position) : null;
        foreach ($field === null ? $relatedResource?->allFields() ?? [] : [] as $candidate) {
            if ($candidate->name() === $position && !$candidate instanceof RelationInterface) {
                $field = $candidate;
            }
        }

        return SortByField::make($position, $field?->column() ?? $position);
    }

    /**
     * The sorts a relation adds to the related type's: its own `withSorts()`, and the
     * position sort of a positioned `HasMany`, whose field belongs to the related type
     * and is accepted as a sort here even when that type doesn't sort by it.
     *
     * @return list<SortInterface>
     */
    public static function relationSorts(RelationInterface $relation, ?AbstractResource $relatedResource): array
    {
        $position = $relation instanceof PivotRelationInterface ? null : self::positionSort($relation, $relatedResource);

        return $position === null ? $relation->sorts() : SortMatcher::merge([$position], $relation->sorts());
    }

    /**
     * Each pivot sort key routed to the `pivot` join alias.
     *
     * @return array<string, string>
     */
    private function pivotSortAliases(RelationInterface $relation): array
    {
        $aliasOf = [];
        foreach (PivotFields::sortsFor($relation) as $sort) {
            $aliasOf[$sort->key()] = 'pivot';
        }
        $own = $relation instanceof DefaultSortedRelationInterface ? \array_map(static fn(SortDirective $directive): SortInterface => $directive->sort, $relation->defaultSort()) : [];
        foreach ([...$relation->sorts(), ...$own] as $sort) {
            if (self::readsPivotRow($sort)) {
                $aliasOf[$sort->key()] = 'pivot';
            }
        }

        return $aliasOf;
    }

    /**
     * Whether a filter or sort reaches through a path starting at `pivot`, the pivot row
     * of the relation it runs under, which only the provider's pivot query joins.
     */
    public static function readsPivotRow(FilterInterface|SortInterface $item): bool
    {
        $through = $item instanceof ReachesThrough ? $item->throughRelations() : null;

        return $through !== null && \explode('.', $through)[0] === RelationPath::PIVOT;
    }

    /**
     * `$sorts` without those reading the pivot row, off the pivot query.
     *
     * @param list<SortInterface> $sorts
     *
     * @return list<SortInterface>
     */
    private static function readableSorts(array $sorts, bool $pivot): array
    {
        return $pivot ? $sorts : \array_values(\array_filter($sorts, static fn(SortInterface $sort): bool => !self::readsPivotRow($sort)));
    }

    /**
     * The relation's declared filters with the value cast auto-attached to each
     * `pivot.`-columned filter that carries no explicit deserializer: strip the
     * `pivot.` prefix to the real pivot column, find the declared pivot field backing
     * that column ({@see PivotFields::fieldForColumn()}) and attach
     * `fn($v) => PivotFields::cast($v, $field)` so a typed pivot column (a `DateTime`
     * /`bool`) binds the typed value the field deserializes to. An explicit
     * `->deserializeUsing()` on the authored filter still wins. The cast only attaches to
     * a {@see Where} pivot filter: a `WhereIn`/`WhereNotIn` binds its list as its own
     * `deserializeUsing()` returns it, and `WhereNull`/`WhereNotNull` carry no value. A non-`pivot.` filter is returned unchanged, and a
     * filter family gets the same cast on each filter it resolves.
     *
     * @return list<FilterInterface>
     */
    private function withPivotCasts(RelationInterface $relation, ?string $parentType): array
    {
        $filters = [];
        foreach ($relation->allFilters() as $filter) {
            $filters[] = $filter instanceof FilterFamilyInterface
                ? new PivotTreatedFilterFamily($filter, fn(FilterInterface $resolved): FilterInterface => $this->withPivotCast($relation, $this->guardFamilyPivotPath($filter, $relation, $parentType, $resolved)))
                : $this->withPivotCast($relation, $filter);
        }

        return $filters;
    }

    /**
     * Refuses a filter `$family` resolves whose `pivot.`-prefixed path goes on from the pivot
     * row to an entity no single registered type serves. The cache warm-up refuses such a
     * declared filter, but a family resolves its filters per request, so the fault surfaces
     * here as a `500` rather than walking those rows without any type's scope or read rules.
     *
     * @throws \LogicException
     */
    private function guardFamilyPivotPath(FilterFamilyInterface $family, RelationInterface $relation, ?string $parentType, FilterInterface $filter): FilterInterface
    {
        if ($filter instanceof WhereGroup) {
            foreach ($filter->children as $child) {
                $this->guardFamilyPivotPath($family, $relation, $parentType, $child);
            }

            return $filter;
        }

        $pivotRows = $this->readRouter?->pivotRows();
        $path = match (true) {
            $filter instanceof WhereHas, $filter instanceof WhereDoesntHave, $filter instanceof WhereHasMatching => $filter->relationship,
            $filter instanceof WhereThrough, $filter instanceof WhereThroughIn => $filter->path,
            default => '',
        };
        $segments = \explode('.', $path);
        if ($pivotRows === null || $parentType === null || !$relation instanceof PivotRelationInterface || \count($segments) < 2 || $segments[0] !== 'pivot') {
            return $filter;
        }

        try {
            $pivotRows->pivotRowRelation($relation, $parentType, $segments[1]);
        } catch (\LogicException $e) {
            throw new \LogicException(\sprintf(
                'The filter family "%s" of relation "%s" on type "%s" resolved the filter "%s" to the path "%s", which goes on from the pivot row to an entity no single registered type serves, so no type\'s read rules can apply to the rows it reaches. %s This is a declaration fault the cache warm-up refuses on a declared filter: register exactly one resource type for that entity, or resolve the family to a path that does not reach it.',
                $family->key(),
                $relation->name(),
                $parentType,
                $filter->key(),
                $path,
                $e->getMessage(),
            ), 0, $e);
        }

        return $filter;
    }

    /**
     * Attaches the field cast to a single `pivot.`-columned {@see Where} that carries
     * no explicit deserializer; returns every other filter unchanged.
     */
    private function withPivotCast(RelationInterface $relation, FilterInterface $filter): FilterInterface
    {
        if (!$filter instanceof Where || $filter->deserialize !== null) {
            return $filter;
        }

        $column = $this->pivotColumn($filter->column);
        if ($column === null) {
            return $filter;
        }

        $field = PivotFields::fieldForColumn($relation, $column);
        if ($field === null) {
            return $filter;
        }

        // The value deserializer lives on the WhereBuilder; the built Where VO is
        // readonly, so thread every property through a fresh VO with the pivot cast
        // attached (identical to the old copy-on-write `deserializeUsing()` wither).
        return new Where(
            $filter->key,
            $filter->column,
            $filter->operator,
            static fn(mixed $value): mixed => PivotFields::cast($value, $field),
            $filter->singular,
            $filter->default,
            $filter->hasDefault,
            $filter->constraints,
            $filter->description,
            $filter->hasExample,
            $filter->example,
            $filter->fixedValue,
            $filter->hasFixed,
        );
    }

    /**
     * Drops every filter whose column is `pivot.`-prefixed, so the in-memory provider
     * and the include/count Doctrine paths (which pass `includePivotFields: false` and
     * an empty `aliasOf`) never see a pivot-column filter: in-memory the requested
     * pivot key stays unrecognised (`400`), and the include/count paths never route a
     * `pivot.`-column to the root alias (a `root.pivot.position` path is not a valid
     * Doctrine field path). A filter family stays, but a filter it resolves to a
     * `pivot.` column is dropped the same way, so its key is unrecognised too.
     *
     * @param list<FilterInterface> $filters
     *
     * @return list<FilterInterface>
     */
    private function withoutPivotFilters(array $filters): array
    {
        $kept = [];
        foreach ($filters as $filter) {
            if ($filter instanceof FilterFamilyInterface) {
                $kept[] = new PivotTreatedFilterFamily($filter, fn(FilterInterface $resolved): ?FilterInterface => $this->pivotColumn($this->columnOf($resolved)) === null ? $resolved : null);
            } elseif ($this->pivotColumn($this->columnOf($filter)) === null) {
                $kept[] = $filter;
            }
        }

        return $kept;
    }

    /**
     * The pivot column a filter targets — its `pivot.`-stripped column — or null when
     * the filter does not target the pivot alias (no `pivot.` prefix). Only the leading
     * `pivot.` segment is stripped, so an embeddable pivot column (`pivot.meta.x`)
     * yields `meta.x`.
     */
    private function pivotColumn(string $column): ?string
    {
        return \str_starts_with($column, self::PIVOT_PREFIX)
            ? \substr($column, \strlen(self::PIVOT_PREFIX))
            : null;
    }

    /**
     * Whether `$filter` is a relationship filter a `pivot.` prefix points at the pivot
     * row: a `WhereHas`, `WhereDoesntHave` or `WhereHasMatching` relationship, or a
     * `WhereThrough` or `WhereThroughIn` path. A column filter is not one.
     */
    public static function startsFromPivotRow(FilterInterface $filter): bool
    {
        $target = match (true) {
            $filter instanceof WhereHas,
            $filter instanceof WhereDoesntHave,
            $filter instanceof WhereHasMatching => $filter->relationship,
            $filter instanceof WhereThrough,
            $filter instanceof WhereThroughIn => $filter->path,
            default => '',
        };

        return \str_starts_with($target, self::PIVOT_PREFIX);
    }

    /**
     * What a filter targets, so a `pivot.` prefix routes it to the pivot row: the
     * declared `column` of a scalar filter ({@see Where} and its operators,
     * {@see WhereIn}/{@see WhereNotIn}, {@see WhereNull}/{@see WhereNotNull}, {@see WhereSet}), the
     * relationship of an existence filter ({@see WhereHas}/{@see WhereDoesntHave}, the
     * bundle's {@see WhereHasMatching}), or the path of a traversal
     * ({@see WhereThrough}/{@see WhereThroughIn}). Any other filter, a custom one or a
     * group, targets nothing a prefix could mark, so it is reported as the empty
     * string, never `pivot.`.
     */
    private function columnOf(FilterInterface $filter): string
    {
        if (self::readsPivotRow($filter) && $filter instanceof ReachesThrough) {
            return self::PIVOT_PREFIX . \substr((string) $filter->throughRelations(), \strlen(RelationPath::PIVOT) + 1);
        }

        return match (true) {
            $filter instanceof Where,
            $filter instanceof WhereIn,
            $filter instanceof WhereNotIn,
            $filter instanceof WhereNull,
            $filter instanceof WhereNotNull,
            $filter instanceof WhereSet => $filter->column,
            $filter instanceof WhereHas,
            $filter instanceof WhereDoesntHave,
            $filter instanceof WhereHasMatching => $filter->relationship,
            $filter instanceof WhereThrough,
            $filter instanceof WhereThroughIn => $filter->path,
            default => '',
        };
    }

    /**
     * Maps each pivot filter/sort key to the `pivot` join alias the Doctrine pivot
     * query uses, so the alias-aware {@see CriteriaApplier} applies a pivot directive
     * on the association-entity join and a related directive on the root. The string
     * 'pivot' MUST equal the join alias
     * {@see \haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineDataProvider::pivotQuery()}
     * inner-joins the association entity under.
     *
     * Filter aliases derive from the relation's own author-declared `pivot.`-columned
     * filters — a filter whose column is `pivot.`-prefixed routes BY ITS KEY to the
     * pivot alias (the key is independent of the column, so the routing keys on the
     * wire key while the column-strip + cast key on the column). Sort aliases still
     * derive from the auto-derived pivot sort vocabulary ({@see PivotFields::sortsFor()},
     * keyed by the pivot field name): pivot sorts remain zero-config.
     *
     * A filter family's keys are only known once requested, so each requested key a
     * relation family resolves to a `pivot.`-columned filter routes to the pivot alias
     * as well. An exact filter of the merged vocabulary always wins the key, as it does
     * in the applier.
     *
     * @param list<FilterInterface> $filters the merged filter vocabulary of the criteria
     *
     * @return array<string, string>
     */
    private function pivotAliases(RelationInterface $relation, array $filters, QueryParameters $queryParameters, ?JsonApiRequestInterface $request): array
    {
        $aliasOf = [];
        foreach ($relation->allFilters() as $filter) {
            if (!$filter instanceof FilterFamilyInterface && $this->pivotColumn($this->columnOf($filter)) !== null) {
                $aliasOf[$filter->key()] = 'pivot';
            }
        }
        if ($request !== null) {
            foreach (\array_keys($queryParameters->filter) as $key) {
                $resolved = FilterMatcher::match($filters, (string) $key, $request);
                if ($resolved !== null && !\in_array($resolved, $filters, true) && $this->pivotColumn($this->columnOf($resolved)) !== null) {
                    $aliasOf[(string) $key] = 'pivot';
                }
            }
        }
        return [...$aliasOf, ...$this->pivotSortAliases($relation)];
    }

    /**
     * The filters a linkage read folds the defaults of: the related type's and the
     * relation's own, without the pivot ones, as a count reads them.
     *
     * @return list<FilterInterface>
     */
    private function linkageFilters(?AbstractResource $relatedResource, RelationInterface $relation): array
    {
        return $this->mergeFilters($this->relatedFilters($relatedResource, $relation), $this->withoutPivotFilters($relation->allFilters()));
    }

    /**
     * The related type's filters as the relation applies them, without each default
     * the relation drops through `withoutFilterDefaults()`.
     *
     * @return list<FilterInterface>
     */
    private function relatedFilters(?AbstractResource $relatedResource, RelationInterface $relation): array
    {
        return RelationFilters::relatedFilters($relation, $relatedResource?->allFilters() ?? []);
    }

    /**
     * Merges two filter vocabularies through core's {@see FilterMatcher::merge()}, so a
     * clash resolves to the later list's declaration (the more specific scope wins,
     * core docs/relations.md) while a filter family stays beside an exact filter
     * sharing its key. The order `[...$resourceFilters, ...$relationFilters]` is
     * preserved before the dedup.
     *
     * @param list<FilterInterface> $resourceFilters
     * @param list<FilterInterface> $relationFilters
     *
     * @return list<FilterInterface>
     */
    private function mergeFilters(array $resourceFilters, array $relationFilters): array
    {
        return FilterMatcher::merge($resourceFilters, $relationFilters);
    }
}
