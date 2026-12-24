<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Exception\QueryParamUnrecognized;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Request\RelatedQuery;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;
use haddowg\JsonApi\Resource\Sort\SortMatcher;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\RelationshipPagination;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\Serializer\WindowedRelationshipLinkage;
use haddowg\JsonApiBundle\Serializer\WindowedRelationshipPagination;
use haddowg\JsonApiBundle\Serializer\WindowedRelationshipResult;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;

/**
 * Windows every to-many relation whose linkage DATA renders for the request (a
 * relation included at the primary level, default-includes honoured, or one whose
 * linkage renders anyway, as the include walk decides) of a fetched page of parents to
 * PAGE 1 of the set the Relationship Queries profile's per-relationship sort/filter
 * orders, under the negotiated profile. A lazy to-many that renders links only is left
 * untouched: windowing it would waste a fetch and leak the filtered linkage the lazy
 * default omits (see {@see windowableRelations()}). It is the include/linkage twin of the
 * related-collection ENDPOINT: where the endpoint reads the request's plain
 * `?sort`/`?filter`, this reads the `relatedQuery[<path>][sort|filter]` the profile
 * carries from the primary request, addressing the relationship by its include path
 * (its relation name at the top level).
 *
 * Without the profile a rendered to-many is still cut to its first page, by the
 * {@see RelatedIncludeBatcher} at every level of the document, through the same
 * {@see firstPages()} read this window uses.
 *
 * For each rendered to-many relation it, ONCE over the whole page:
 *  - reads the relation's {@see RelatedQuery} (its sort + filter) from the request;
 *  - resolves the page-1 paginator ({@see Server::linkagePaginator()}: relation ->
 *    related resource -> server default) and assembles the page-1 criteria, both
 *    independent of the parent;
 *  - applies the relatedQuery sort/filter — over the SAME merged vocabulary the
 *    endpoint uses (the related resource's filters/sorts merged with the relation's
 *    own scoped {@see RelationInterface::filters()}/{@see RelationInterface::sorts()},
 *    core docs/relations.md) — through the provider's batched
 *    {@see DataProviderInterface::fetchRelatedCollectionBatch()} seam (so an unknown
 *    sort/filter key is the endpoint's same `400`, and the scoping/count-free vs
 *    countable distinction is reused verbatim) for the WHOLE page in one round-trip;
 *  - per parent, records the page-1 items as a {@see RelationshipLinkage} supplied to
 *    core OUT-OF-BAND (the relationship-linkage seam) — NOT written onto
 *    the parent's relation property — so the linkage `data` IS page 1 of the
 *    profile-ordered set (the `sort` selects which members land on page 1 — page is out
 *    for includes) WHILE any relation sharing the backing column still renders its own
 *    membership (a destructive property write would leak the filtered
 *    page onto a column-sharing bystander, and on Doctrine flip its load-state);
 *  - per parent, builds a {@see RelationshipPagination} carrying the page + the
 *    plain-form (`sort=…&filter[…]=…`) query string, so core emits the relationship
 *    object's `first`/`prev`/`next` (+`last` when countable) links against the
 *    relationship-linkage endpoint in the spec's plain form, never the profile's
 *    `relatedQuery[…]` form.
 *
 * The page-1 windowing is BATCHED: ONE
 * {@see DataProviderInterface::fetchRelatedCollectionBatch()} per windowed relation
 * scopes the whole page of parents, so a collection include of N relations over M
 * parents is O(N) provider round-trips, NOT O(M*N) — the per-parent fetch loop is
 * retired. A
 * to-one relation, a relation with neither a paginator nor any relatedQuery, and any
 * relation core does not render are left untouched (today's full-collection
 * behaviour).
 *
 * The result pairs a {@see WindowedRelationshipPagination} and a
 * {@see WindowedRelationshipLinkage} in a {@see WindowedRelationshipResult}, each keyed
 * by the parent's object identity then relation name, so the render seams resolve a page
 * back to the very object the serializer holds. Returns `null` when the profile was not
 * negotiated, so the handler clears the seams and renders exactly as before the profile
 * existed.
 */
final class RelationshipWindowBatcher
{
    /**
     * The first pages read since {@see forget()}, keyed by what they were read with, so
     * relations over one association that read it the same way share one read.
     *
     * @var array<string, list<CollectionResult<object>>>
     */
    private array $shared = [];

    /**
     * Whether each shared read returned its members by identifier, keyed as {@see $shared}.
     *
     * @var array<string, bool>
     */
    private array $sharedByIdentifier = [];

    public function __construct(
        private readonly DataProviderRegistry $providers,
        private readonly TypeMetadataResolver $types,
        private readonly RelationCriteriaFactory $relationCriteria,
        private readonly RelatedReadRouter $router,
        // The same optional filter-value validator the CrudOperationHandler carries
        // (wired only when `symfony/validator` is present): the profile/include path
        // validates a relatedQuery filter VALUE against the per-relation merged
        // vocabulary at the two points criteria is assembled — to-one nulling and the
        // to-many window — so a mistyped relatedQuery value is the endpoint's same 400
        // here too. Null without the validator, exactly
        // as the handler degrades; only RAW client input is validated (docs/data-layer.md).
        private readonly ?\haddowg\JsonApiBundle\Validation\FilterValueValidator $filterValues = null,
    ) {}

    /**
     * Builds the per-page relationship-window seam for `$type`'s rendered to-many
     * relations, or `null` when the request did not negotiate the Relationship
     * Queries profile (so the handler skips the injection and renders unchanged).
     *
     * @param list<object> $parents the already-fetched page of parents
     */
    public function batch(Server $server, string $type, array $parents, JsonApiRequestInterface $request): ?WindowedRelationshipResult
    {
        if (!$request->isProfileRequested(RelationshipQueriesProfile::URI)) {
            return null;
        }

        $allRelations = $this->types->readableRelationsFor($server, $type, $request);

        // The monomorphic to-one relations addressed by a filter-only relatedQuery: a
        // relation filter that excludes a to-one's single target nulls the linkage (and
        // omits the include) — the to-one twin of the windowed to-many.
        $toOneFiltered = $this->toOneFilteredRelations($allRelations, $request);

        // Up-front path validation (core delegates this to the host): every
        // relatedQuery/rQ path the client addressed MUST resolve to a windowable
        // (monomorphic to-many) relation of the primary type — or a monomorphic to-one
        // addressed with `[filter]` ONLY (a `[sort]`/`[page]` on a
        // to-one stays a 400, a single member has nothing to order or page). An unknown
        // path (a typo, a relation of an included resource via an unhandled dotted path)
        // is the related-collection endpoint's same `400`, with `source.parameter` the
        // offending profile param — never a silent no-op. Runs before the
        // `$parents === []` short-circuit so an empty page still rejects a bad path.
        $this->validatePaths($allRelations, $request);

        if ($parents === []) {
            return null;
        }

        // Null each filter-excluded to-one's linkage across the page in ONE batched match
        // per relation (no N+1) — runs whether or not any to-many is windowed — supplied
        // out of band as an empty to-one. It produces no
        // pagination entry (a to-one has none).
        $excluded = $this->nullExcludedToOnes($server, $type, $parents, $toOneFiltered, $request);

        // The to-many relations to window — restricted to those whose linkage DATA renders
        // for THIS request: a relation that is included at the primary
        // level (honouring default-includes) or renders data unconditionally (`withData()`).
        // A lazy, links-only, not-included to-many is NOT windowed — windowing it would
        // both waste a fetch AND leak, because writing page 1 onto the parent property flips
        // the storage load-state predicate to "loaded" so core's shouldDeferLinkage() stops
        // deferring and renders the filtered linkage the lazy default omits. Resolved off the
        // non-empty page's first parent as the representative, mirroring RelatedIncludeBatcher.
        $windowable = $this->windowableRelations($server, $type, $allRelations, $parents, $request);
        $relations = \array_column($windowable, 'relation');

        // A to-many that is addressed by a relatedQuery sort/filter but NOT windowed (it
        // renders links-only this request) must STILL reject an unknown sort/filter KEY
        // with the related-collection endpoint's same `400`: the path
        // resolves and the key vocabulary is the same whether or not the linkage renders,
        // so a typo'd key is a client error regardless. The window fetch normally surfaces
        // that `400` as a side effect — but a gated relation never fetches, so the keys are
        // validated here directly against the merged vocabulary, with NO query and NO
        // property mutation (so no leak). The windowed relations validate their keys through
        // the fetch as before, so this only covers the gated remainder.
        $this->validateUnwindowedRelatedQueryKeys($server, $type, $allRelations, $relations, $request);

        if ($relations === []) {
            return $excluded === [] ? null : new WindowedRelationshipResult(null, new WindowedRelationshipLinkage([], $excluded));
        }

        // Snapshot every windowable column for every parent once, keyed by object id then
        // column: the snapshot carries the container type each page is wrapped in.
        $snapshots = [];
        foreach ($parents as $parent) {
            $snapshots[\spl_object_id($parent)] = $this->snapshotColumns($parent, $relations);
        }

        // ONE batch fetch per windowed relation over the WHOLE page, replacing the
        // per-parent fetch loop: a collection include of N windowable
        // relations over M parents is O(N) provider round-trips, not O(M*N). For each
        // relation, fetch the page-1 windowed batch once, then
        // record each parent's page-1 linkage + relationship-object pagination — WITHOUT
        // writing the page onto the parent property: the page is supplied
        // to core OUT-OF-BAND through the relationship-linkage seam, so a relation sharing
        // the column (a not-windowed lazy bystander, or another windowed relation) renders
        // its OWN membership rather than this relation's filtered page (which a destructive
        // column write would leak, and on Doctrine flip the load-state to "loaded").
        $pages = [];
        $linkages = [];
        foreach ($windowable as ['relation' => $relation, 'parents' => $rendering]) {
            foreach ($this->windowRelationOverPage($server, $type, $rendering, $relation, $request, $snapshots) as $objectId => $window) {
                if ($window['page'] !== null) {
                    $pages[$objectId][$relation->name()] = $window['page'];
                }
                $linkages[$objectId][$relation->name()] = $window['linkage'];
            }
        }

        // Nothing writes a to-many column, so the parents are
        // pristine and any bystander renders its true membership; the windowed relations
        // read their pages from the linkage seam.
        return $pages === [] && $linkages === [] && $excluded === []
            ? null
            : new WindowedRelationshipResult(
                $pages === [] ? null : new WindowedRelationshipPagination($pages),
                $linkages === [] && $excluded === [] ? null : new WindowedRelationshipLinkage($linkages, $excluded),
            );
    }

    /**
     * Whether the primary resources' `$relation` renders in `included`, by the request's
     * `include` or the resource's default includes.
     *
     * @param list<object> $parents
     */
    private function includedAtRoot(Server $server, string $type, array $parents, RelationInterface $relation, JsonApiRequestInterface $request): bool
    {
        if ($parents === []) {
            return false;
        }

        $resource = $this->types->resourceFor($server, $type);
        $defaults = $resource === null ? [] : \array_flip($resource->getDefaultIncludedRelationships($parents[0]));

        return $request->isIncludedRelationship('', $relation->name(), $defaults);
    }

    /**
     * Checks the request's `relatedQuery` against the relations of `$type` without reading
     * anything: each path must be addressable, and each addressed relation must accept
     * its sort and filter keys and values. A write runs this before it stores anything,
     * so a query its response would refuse fails the request instead of answering a `400`
     * for a write that went through.
     */
    public function check(Server $server, string $type, JsonApiRequestInterface $request): void
    {
        if (!$request->isProfileRequested(RelationshipQueriesProfile::URI)) {
            return;
        }

        $relations = $this->types->readableRelationsFor($server, $type, $request);
        $this->validatePaths($relations, $request);
        $this->validateUnwindowedRelatedQueryKeys($server, $type, $relations, [], $request);

        foreach ($this->toOneFilteredRelations($relations, $request) as $relation) {
            $criteria = $this->toOneCriteria($server, $type, $relation, $request);
            if ($criteria !== null) {
                $filter = $request->getRelatedQuery($relation->name())->filter;
                FilterMatcher::directives($filter, $criteria->filters, $criteria->request);
                $this->filterValues?->validate($filter, $criteria->filters, $criteria->request, $criteria->paths);
            }
        }
    }

    /**
     * Refuses every `relatedQuery` path. A response rendering resources of several types,
     * a polymorphic related read or an action answering with mixed types, has no single
     * type whose relations a path could name.
     */
    public function refuse(JsonApiRequestInterface $request): void
    {
        if ($request->isProfileRequested(RelationshipQueriesProfile::URI)) {
            $this->validatePaths([], $request);
        }
    }

    /**
     * Windows ONE relation over the whole page of parents through {@see firstPages()},
     * then per parent records the page-1 linkage ({@see RelationshipLinkage}, supplied to
     * core out-of-band so the page is NOT written onto the parent property) and its
     * {@see RelationshipPagination}.
     *
     * Returns a `spl_object_id(parent) => ['page' => ?RelationshipPagination,
     * 'linkage' => RelationshipLinkage]` map of the parents whose relation was windowed;
     * a relation that is not paginated AND not re-ordered/filtered for this request (no
     * relatedQuery and no effective paginator) yields an empty map and renders off its
     * (untouched) property exactly as before.
     *
     * @param list<object>                     $parents
     * @param array<int, array<string, mixed>> $snapshots `spl_object_id(parent) => [column => original value]`
     *
     * @return array<int, array{page: ?RelationshipPagination, linkage: RelationshipLinkage}>
     */
    private function windowRelationOverPage(
        Server $server,
        string $type,
        array $parents,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        array $snapshots,
    ): array {
        $column = $relation->column() ?? $relation->name();

        $windows = [];
        // A computed relation's window loads what its closure returns first, together,
        // when the document reads it past its id. A relatedQuery sort or filter does, and
        // the router loads for that itself.
        $loadComputed = $this->router->isComputed($relation)
            && $this->router->readsComputedTargets($server, $relation, $this->includedAtRoot($server, $type, $parents, $relation, $request));
        foreach ($this->firstPages($server, $type, $parents, $relation, $request, $request->getRelatedQuery($relation->name()), root: true, loadComputed: $loadComputed) ?? [] as $objectId => $window) {
            // Wrapped to the column's container so the serializer reads the same shape it
            // would off the property.
            $windows[$objectId] = [
                'page' => $window['page'],
                'linkage' => new RelationshipLinkage($this->asContainer($window['items'], $snapshots[$objectId][$column] ?? null)),
            ];
        }

        return $windows;
    }

    /**
     * The first page of a to-many `$relation` for each of `$parents` (all of `$type`),
     * read the way its related endpoint reads it: under {@see Server::linkagePaginator()},
     * in its default order, narrowed by the filter defaults its endpoint folds in, and by
     * `$relatedQuery` when the request addresses one. A monomorphic relation is read for
     * the whole page in one {@see DataProviderInterface::fetchRelatedCollectionBatch()}
     * call, falling back to the related endpoint's per-parent read when the provider
     * cannot batch it; a polymorphic one is cut from each parent's members, narrowed per
     * member type as its related endpoint narrows them.
     *
     * Each entry is keyed by the parent's object id and holds the page's members and
     * its {@see RelationshipPagination}, `null` when the relation is not paginated and a
     * `$relatedQuery` only reorders or narrows it. `$root` marks a relation of the
     * request's primary resources, the only ones a `?withCount` names. `$loadComputed`
     * loads the members a computed relation's closure returns before the page is cut
     * ({@see RelatedReadRouter::loadRows()}).
     *
     * Returns `null` when the relation has no page to cut: it is not paginated and no
     * `$relatedQuery` applies, it is a `MorphToMany` declared with `identifiedBy()` (read
     * through {@see RelatedReadRouter::identifiedPages()}), or no provider serves its
     * related type.
     *
     * @param list<object> $parents
     *
     * @return array<int, array{page: ?RelationshipPagination, items: list<object>}>|null
     */
    public function firstPages(
        Server $server,
        string $type,
        array $parents,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        ?RelatedQuery $relatedQuery = null,
        bool $root = false,
        bool $loadComputed = false,
        bool $identifiersOnly = false,
    ): ?array {
        if (!$relation->isToMany() || RelatedReadRouter::identifiesMembers($relation)) {
            return null;
        }

        $relatedQuery ??= new RelatedQuery();
        $polymorphic = Polymorphism::of($relation);
        $relatedType = $relation->relatedTypes()[0] ?? null;
        if ($relatedType === null || (!$polymorphic && !$this->providers->supportsType($relatedType))) {
            return null;
        }

        $relatedResource = $polymorphic ? null : $this->types->resourceFor($server, $relatedType);
        $pageRequest = RelationshipPagination::firstPageRequest($request, $relatedQuery);
        $paginator = $server->linkagePaginator($relation)?->resolve($pageRequest);

        // No paginator and no relatedQuery: the relationship is neither sliced nor
        // re-ordered or narrowed from the primary request, so it renders its whole set.
        if ($paginator === null && $relatedQuery->isEmpty()) {
            return null;
        }

        $window = $paginator?->window($pageRequest);

        // A first page is counted only when its paginator counts (`withCount()`) or the
        // client named the relation in `?withCount`, which names the primary resources'
        // relations. A cursor page has no total, so it never counts here.
        $countRequested = $root && $relation->isCountable() && $request->countsRelationship($relation->name());
        $wantsCount = !$paginator instanceof CursorPaginator
            && (($paginator?->wantsCount() ?? false) || $countRequested);

        // A relation the provider reads through its pivot query sorts by its pivot
        // fields, as its default order may; a first page takes no pivot filter.
        $criteria = $this->relationCriteria->criteriaFor(
            new QueryParameters(
                fields: [],
                includes: [],
                sort: $relatedQuery->sortFields(),
                filter: $relatedQuery->filter,
                pagination: $pageRequest->getPagination(),
            ),
            $relatedResource,
            $relation,
            $window,
            includePivotFields: $this->router->isPivot($relation),
            wantsCount: $wantsCount,
            request: $request,
            pivotSorts: $this->router->isPivot($relation),
            resources: $server,
            parentType: $type,
        );
        if ($identifiersOnly) {
            $criteria = $criteria->withIdentifiersOnly(true);
        }

        // A mistyped relatedQuery filter value is the endpoint's same 400. Raw client
        // input only; a no-op without the validator.
        $this->filterValues?->validate($relatedQuery->filter, $criteria->filters, $criteria->request, $criteria->paths);

        // Relations over one association that read it the same way share one read.
        $shareKey = $relatedQuery->isEmpty() && !$polymorphic && !$this->router->isComputed($relation)
            && !$this->relationCriteria->hasFilterDefaults($relatedResource, $relation)
            ? $this->shareKey($type, $relatedType, $parents, $relation, $criteria)
            : null;
        // A read by identifier serves only another one, while a read of rows serves both.
        $results = $shareKey !== null && isset($this->shared[$shareKey]) && (!$this->sharedByIdentifier[$shareKey] || $criteria->identifiersOnly)
            ? $this->shared[$shareKey]
            : ($polymorphic
                ? $this->polymorphicResults($server, $parents, $relation, $criteria, $pageRequest, $loadComputed)
                : $this->batchedResults($server, $type, $parents, $relation, $relatedType, $criteria, $pageRequest, $loadComputed));
        if ($shareKey !== null && (!isset($this->shared[$shareKey]) || $this->sharedByIdentifier[$shareKey])) {
            $this->shared[$shareKey] = $results;
            $this->sharedByIdentifier[$shareKey] = $criteria->identifiersOnly;
        }

        // A page the client asked to count links to pages that count too; one the
        // paginator counts needs no parameter for that.
        $queryString = $relatedQuery->toPlainQueryString(counted: $wantsCount && !($paginator?->wantsCount() ?? false));
        $relatedSerializer = !$polymorphic && $server->hasSerializerFor($relatedType) ? $server->serializerFor($relatedType) : null;

        $pages = [];
        foreach ($parents as $index => $parent) {
            $result = $results[$index];
            $items = \array_values(\array_filter(
                \is_array($result->items) ? \array_values($result->items) : \iterator_to_array($result->items, false),
                static fn(mixed $item): bool => \is_object($item),
            ));

            $page = null;
            if ($paginator !== null) {
                $page = RelationshipPagination::firstPage(
                    $paginator,
                    $pageRequest,
                    $items,
                    $result,
                    $wantsCount,
                    $queryString,
                    $items === [] || $relatedSerializer === null ? null : self::idOf($relatedSerializer, $items[0]),
                    $items === [] || $relatedSerializer === null ? null : self::idOf($relatedSerializer, $items[\array_key_last($items)]),
                );
            }

            $pages[\spl_object_id($parent)] = ['page' => $page, 'items' => $items];
        }

        return $pages;
    }

    /**
     * The wire id of a page's `$item`: a member the provider returned by identifier, or a
     * row through its serializer.
     */
    private static function idOf(\haddowg\JsonApi\Serializer\SerializerInterface $serializer, object $item): string
    {
        return $item instanceof \haddowg\JsonApi\Schema\Relationship\IdentifiedMember ? (string) $item->id : $serializer->getId($item);
    }

    /**
     * Forgets the first pages read so far, so a later read loads afresh.
     */
    public function forget(): void
    {
        $this->shared = [];
        $this->sharedByIdentifier = [];
    }

    /**
     * What a first page of `$relation` over `$parents` is read with: the association or
     * foreign key, the window, the count and the order. A relation narrowed by a filter default or a
     * `relatedQuery`, a polymorphic one and one whose value its own closure computes are
     * never shared, so nothing else tells two reads apart.
     *
     * @param list<object> $parents
     */
    private function shareKey(string $type, string $relatedType, array $parents, RelationInterface $relation, CollectionCriteria $criteria): string
    {
        $order = [];
        foreach ($criteria->defaultSort as $directive) {
            $sort = $directive->sort;
            $order[] = [$sort::class, $sort->key(), $sort instanceof \haddowg\JsonApi\Resource\Sort\SortByField ? $sort->column : null, $directive->descending];
        }

        return \serialize([
            $type,
            $relatedType,
            // Relations through one foreign key read the same rows, whatever their names.
            // An inverse relation reads another type's link rows, whatever is stored under its name.
            match (true) {
                ForeignKey::nameOf($relation) !== null => "\0fk\0" . ForeignKey::nameOf($relation),
                RelatedReadRouter::isInverse($relation) => "\0inverse\0" . $relation->name(),
                default => $relation->column() ?? $relation->name(),
            },
            $this->router->isPivot($relation),
            $criteria->window,
            $criteria->wantsCount,
            $order,
            \array_map(\spl_object_id(...), $parents),
        ]);
    }

    /**
     * Each parent's page of a monomorphic relation, in `$parents` order: one batch for
     * the whole page through the router, else the related endpoint's own per-parent
     * read when the provider cannot batch it.
     *
     * @param list<object> $parents
     *
     * @return list<CollectionResult<object>>
     */
    private function batchedResults(Server $server, string $type, array $parents, RelationInterface $relation, string $relatedType, CollectionCriteria $criteria, JsonApiRequestInterface $pageRequest, bool $loadComputed): array
    {
        $batch = $this->router->batch($server, $type, $parents, $relation, $criteria, $pageRequest, $loadComputed);
        $serializer = $server->serializerFor($type);

        if ($batch->isSupported()) {
            return \array_map(static fn(object $parent): CollectionResult => $batch->for($serializer->getId($parent)), $parents);
        }

        // A value the model computes is cut from what each parent holds.
        if ($batch->isComputed()) {
            return $this->router->memberPages($server, $parents, $relation, $criteria, $pageRequest, $loadComputed);
        }

        // A relation the provider cannot batch is read per parent exactly as its related
        // endpoint reads it.
        $provider = $this->providers->forType($relatedType);

        return \array_map(
            static fn(object $parent): CollectionResult => $provider instanceof PivotAwareProviderInterface && $provider->supportsPivot($relatedType, $relation)
                ? $provider->fetchRelatedPivotCollection($relatedType, $parent, $relation, $criteria, $pageRequest)
                : $provider->fetchRelatedCollection($relatedType, $parent, $relation, $criteria, $pageRequest),
            $parents,
        );
    }

    /**
     * Each parent's page of a polymorphic relation, in `$parents` order.
     *
     * @param list<object> $parents
     *
     * @return list<CollectionResult<object>>
     */
    private function polymorphicResults(Server $server, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $pageRequest, bool $loadComputed): array
    {
        return $this->router->memberPages($server, $parents, $relation, $criteria, $pageRequest, $loadComputed && $this->router->isComputed($relation));
    }

    /**
     * Whether the request's sparse fieldset for `$type` renders `$relation`: it names it, or
     * the relation is declared `notSparseField()` and the fieldset isn't the empty one, and a
     * sparse-by-default relation only when named.
     */
    private static function inFieldset(JsonApiRequestInterface $request, string $type, RelationInterface $relation): bool
    {
        $named = $request->getIncludedFields($type);
        $rendered = $request->isIncludedField($type, $relation->name())
            || (!$relation->isSparseField() && !\in_array('', $named, true));

        return $rendered && (!$relation->isSparseByDefault() || \in_array($relation->name(), $named, true));
    }

    /**
     * The to-many relations among `$allRelations` that may be windowed under the
     * profile: a monomorphic to-many whose linkage DATA renders for THIS request.
     * A polymorphic to-many (members span types — no single related provider or shared
     * vocabulary) and a to-one are excluded; the related/relationship endpoints still
     * serve them directly.
     *
     * A to-many's data renders for this request on every parent when it is INCLUDED at
     * the primary level (`isIncludedRelationship('', name, defaults)`, honouring
     * default-includes). Otherwise, when the sparse fieldset keeps it, it renders on the
     * parents the include walk renders its linkage for
     * ({@see RelatedReadRouter::rendersLinkageData()}): every parent for a `withData()`
     * relation, and for a lazy one the parents whose value storage already holds (an
     * initialised Doctrine collection, any in-memory model) or a computed one. Only those
     * parents are windowed, so a links-only relationship stays links-only and loads nothing.
     * The window and the include walk thereby agree on what renders. The COUNT path
     * ({@see RelationCountBatcher}) is unaffected: a filtered `?withCount` on a
     * not-included to-many still counts the filtered set without loading.
     *
     * Includes are resolved off the page's first parent, mirroring
     * {@see RelatedIncludeBatcher}: `getDefaultIncludedRelationships()` is a type-level
     * declaration, so one parent suffices for the per-type default cascade.
     *
     * @param list<RelationInterface> $allRelations
     * @param list<object>            $parents
     *
     * @return list<array{relation: RelationInterface, parents: list<object>}>
     */
    private function windowableRelations(
        Server $server,
        string $type,
        array $allRelations,
        array $parents,
        JsonApiRequestInterface $request,
    ): array {
        $defaults = \array_flip($server->serializerFor($type)->getDefaultIncludedRelationships($parents[0]));

        $relations = [];
        foreach ($allRelations as $relation) {
            if (!$relation->isToMany()) {
                continue;
            }

            // Polymorphic to-many: no shared vocabulary to window by, even over one
            // type — leave it to its endpoint.
            if (Polymorphism::of($relation)) {
                continue;
            }

            // An included relation is windowed whatever the fieldset, since its page decides
            // the included members.
            if ($request->isIncludedRelationship('', $relation->name(), $defaults)) {
                $relations[] = ['relation' => $relation, 'parents' => $parents];

                continue;
            }

            if (!self::inFieldset($request, $type, $relation)) {
                continue;
            }

            // Otherwise only the parents whose linkage data renders, as the include walk decides.
            $rendering = \array_values(\array_filter(
                $parents,
                fn(object $parent): bool => $this->router->rendersLinkageData($server, $parent, $relation),
            ));
            if ($rendering !== []) {
                $relations[] = ['relation' => $relation, 'parents' => $rendering];
            }
        }

        return $relations;
    }

    /**
     * Validates the relatedQuery sort/filter KEYS of every monomorphic to-many that is
     * addressed by a relatedQuery but is NOT being windowed this request: a links-only,
     * not-included to-many that the rendered-data gate excluded
     * from {@see windowableRelations()}. The window fetch normally surfaces an unknown
     * key as the related-collection endpoint's `400` — but a gated relation never
     * fetches, so the keys are validated here directly against the SAME merged
     * vocabulary the fetch would have ({@see RelationCriteriaFactory::criteriaFor()}),
     * with NO query and NO property mutation. So a typo'd `relatedQuery[<rel>][filter]`/
     * `[sort]` key on a links-only relation is still the endpoint's same `400` (an
     * unknown KEY is a client error regardless of whether the linkage renders), while a
     * valid key on a links-only relation is a clean links-only render (no leak, no
     * query). The windowed relations validate their keys through the fetch as before, so
     * this covers only the gated remainder.
     *
     * @param list<RelationInterface> $allRelations every declared relation of the type
     * @param list<RelationInterface> $windowed     the rendered-data relations being windowed (skipped here)
     */
    private function validateUnwindowedRelatedQueryKeys(
        Server $server,
        string $type,
        array $allRelations,
        array $windowed,
        JsonApiRequestInterface $request,
    ): void {
        $windowedNames = [];
        foreach ($windowed as $relation) {
            $windowedNames[$relation->name()] = true;
        }

        foreach ($allRelations as $relation) {
            // Only monomorphic to-many relations are windowable; a to-one is handled by
            // the nulling path and a polymorphic to-many carries no shared vocabulary.
            if (!$relation->isToMany() || Polymorphism::of($relation)) {
                continue;
            }

            // Skip the relations the fetch already validates (the windowed set).
            if (isset($windowedNames[$relation->name()])) {
                continue;
            }

            $relatedQuery = $request->getRelatedQuery($relation->name());
            if ($relatedQuery->isEmpty()) {
                continue;
            }

            $relatedType = $relation->relatedTypes()[0] ?? null;
            $relatedResource = $relatedType !== null && $this->providers->supportsType($relatedType)
                ? $this->types->resourceFor($server, $relatedType)
                : null;

            $criteria = $this->relationCriteria->criteriaFor(
                new QueryParameters(
                    fields: [],
                    includes: [],
                    sort: $relatedQuery->sortFields(),
                    filter: $relatedQuery->filter,
                    pagination: $request->getPagination(),
                ),
                $relatedResource,
                $relation,
                null,
                includePivotFields: $this->router->isPivot($relation),
                request: $request,
                pivotSorts: $this->router->isPivot($relation),
                resources: $server,
                parentType: $type,
            );

            $this->assertRelatedQueryKeysRecognised($relatedQuery, $criteria);

            // The mistyped-VALUE check rides the same path as the windowed fetch: a links-only
            // relation validates its raw filter
            // values too, so a bad value is the endpoint's same `400` here as well.
            $this->filterValues?->validate($relatedQuery->filter, $criteria->filters, $criteria->request, $criteria->paths);
        }
    }

    /**
     * Throws the related-collection endpoint's same `400` for an unrecognised relatedQuery
     * filter/sort key, mirroring {@see CriteriaApplier}'s key recognition exactly (so the
     * gated links-only path and the fetched windowed path agree): each requested filter key
     * must match a declared {@see \haddowg\JsonApi\Resource\Filter\FilterInterface}
     * through core's {@see FilterMatcher} (filter families included), which also rejects a
     * list filter's value of the wrong shape; each requested sort field (with any leading
     * `-` stripped) must match a declared {@see \haddowg\JsonApi\Resource\Sort\SortInterface}
     * through core's {@see SortMatcher} (sort families included), and a sort requested
     * against a relation that declares none is {@see \haddowg\JsonApi\Exception\SortingUnsupported}.
     *
     * @throws \haddowg\JsonApi\Exception\FilterParamUnrecognized on an unrecognised filter key
     * @throws \haddowg\JsonApi\Exception\FilterValueInvalid      when a list filter's value is not a list it accepts
     * @throws \haddowg\JsonApi\Exception\SortParamUnrecognized   on an unrecognised sort field
     * @throws \haddowg\JsonApi\Exception\SortingUnsupported      when a sort is requested but none are declared
     */
    private function assertRelatedQueryKeysRecognised(RelatedQuery $relatedQuery, CollectionCriteria $criteria): void
    {
        FilterMatcher::directives($relatedQuery->filter, $criteria->filters, $criteria->request);
        SortMatcher::directives($relatedQuery->sortFields(), $criteria->sorts, $criteria->request);
    }

    /**
     * The monomorphic TO-ONE relations among `$allRelations` addressed by a
     * filter-only `relatedQuery`/`rQ` param: a to-one whose path
     * carries a `[filter]` op (and whose raw family ops are filter-only — a `[sort]`/
     * `[page]` would have 400'd in {@see validatePaths()}). A polymorphic to-one carries
     * no shared filter vocabulary, so it is excluded.
     *
     * @param list<RelationInterface> $allRelations
     *
     * @return list<RelationInterface>
     */
    private function toOneFilteredRelations(array $allRelations, JsonApiRequestInterface $request): array
    {
        $filtered = [];
        foreach ($allRelations as $relation) {
            if ($relation->isToMany() || Polymorphism::of($relation)) {
                continue;
            }

            if ($request->getRelatedQuery($relation->name())->filter !== []) {
                $filtered[] = $relation;
            }
        }

        return $filtered;
    }

    /**
     * Nulls each filter-excluded to-one's linkage across the whole page in ONE batched
     * match per relation: for each filtered to-one it resolves the
     * merged filter criteria (related resource ⊕ relation filters, the same vocabulary
     * the related endpoint uses), drives the provider's
     * {@see DataProviderInterface::relatedToOneMatchesBatch()} ONCE over the page (no
     * N+1), and returns an empty to-one ({@see ToOneRelationshipLinkage::none()}) for
     * each parent whose target does not match, so the rendered linkage is `null` and the
     * include is omitted, with nothing written onto the parent. The to-one nulling
     * produces no pagination entry (a to-one has no pagination).
     *
     * @param list<object>            $parents
     * @param list<RelationInterface> $toOneFiltered
     *
     * @return array<int, array<string, ToOneRelationshipLinkage>>
     */
    private function nullExcludedToOnes(
        Server $server,
        string $type,
        array $parents,
        array $toOneFiltered,
        JsonApiRequestInterface $request,
    ): array {
        $excluded = [];
        foreach ($toOneFiltered as $relation) {
            $criteria = $this->toOneCriteria($server, $type, $relation, $request);
            if ($criteria === null) {
                continue;
            }

            // Validate the relatedQuery filter VALUE against the per-relation merged
            // vocabulary before the batched match runs, so a mistyped value on the
            // include/linkage path is the endpoint's same 400. RAW client input only
            // (RelatedQuery::filter), so an author default is
            // never validated (docs/data-layer.md); a no-op without the validator.
            $this->filterValues?->validate($request->getRelatedQuery($relation->name())->filter, $criteria->filters, $criteria->request, $criteria->paths);

            $matches = $this->router->toOneMatches($server, $type, $parents, $relation, $criteria, $request);

            $serializer = $server->serializerFor($type);
            foreach ($parents as $parent) {
                if (($matches[$serializer->getId($parent)] ?? false) === false) {
                    $excluded[\spl_object_id($parent)][$relation->name()] = ToOneRelationshipLinkage::none();
                }
            }
        }

        return $excluded;
    }

    /**
     * The criteria a monomorphic to-one's `relatedQuery` filter matches its target by: the
     * related endpoint's merged vocabulary. `null` when no provider serves the related type.
     */
    private function toOneCriteria(Server $server, string $type, RelationInterface $relation, JsonApiRequestInterface $request): ?CollectionCriteria
    {
        $relatedType = $relation->relatedTypes()[0] ?? null;
        if ($relatedType === null || !$this->providers->supportsType($relatedType)) {
            return null;
        }

        return $this->relationCriteria->criteriaFor(
            new QueryParameters(
                fields: [],
                includes: [],
                sort: [],
                filter: $request->getRelatedQuery($relation->name())->filter,
                pagination: $request->getPagination(),
            ),
            $this->types->resourceFor($server, $relatedType),
            $relation,
            null,
            includePivotFields: false,
            request: $request,
            resources: $server,
            parentType: $type,
        );
    }

    /**
     * Rejects any addressed `relatedQuery`/`rQ` path that is not a windowable
     * (monomorphic to-many) relation of the primary type — an unknown relationship
     * path (including a dotted path the batcher does not address, which only windows
     * top-level relations) or a to-one path addressed with a `[sort]`/`[page]` op
     * (a single member has nothing to order or page) — with the related-collection
     * endpoint's same `400`. A monomorphic to-one addressed with `[filter]` ONLY is
     * ALLOWED through: its single target is matched against the
     * filters and the linkage nulled when excluded.
     *
     * `source.parameter` names the parameter as the client wrote it — the family base
     * it used (`relatedQuery[<path>]` or `rQ[<path>]`), matching core's structural
     * errors rather than normalising to the canonical family. The unknown sort/filter
     * KEY on a valid path is still validated downstream by the fetch (core
     * delegates path/cardinality validation to the host).
     *
     * Core's `parseRelatedQueries()` captures only `sort`+`filter` ops and silently
     * drops a `[page]` op, so a `[page]`-on-to-one cannot be seen through
     * `getRelatedQueryPaths()`/`RelatedQuery` — this reads the RAW
     * `getQueryParam('relatedQuery'/'rQ')` family (populated only when the profile is
     * negotiated) to detect a `[sort]`/`[page]` op on a to-one path.
     *
     * @param list<RelationInterface> $allRelations every declared relation of the type
     */
    private function validatePaths(array $allRelations, JsonApiRequestInterface $request): void
    {
        $windowable = [];
        $toOne = [];
        foreach ($allRelations as $relation) {
            if ($relation->isToMany() && Polymorphism::isMonomorphic($relation)) {
                $windowable[$relation->name()] = true;
            } elseif (!$relation->isToMany() && Polymorphism::isMonomorphic($relation)) {
                $toOne[$relation->name()] = true;
            }
        }

        // Validate the union of the PARSED paths (sort/filter ops) and the RAW family
        // paths: core's parser drops a `[page]` op, so a page-only path is invisible to
        // getRelatedQueryPaths() — but a `[page]`-on-to-one must still 400, so the raw
        // family is scanned too. A path's raw op set decides a to-one's
        // fate: filter-only passes, any sort/page is rejected.
        $rawOps = $this->rawPathOps($request);
        $rawFamilies = $this->rawPathFamilies($request);
        $paths = [...$request->getRelatedQueryPaths(), ...\array_keys($rawOps)];

        $seen = [];
        foreach ($paths as $path) {
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;

            if (isset($windowable[$path])) {
                continue;
            }

            // A monomorphic to-one path is allowed only when its raw family ops are
            // filter-only — a `[sort]` or `[page]` addressed to a to-one is a 400.
            if (isset($toOne[$path]) && ($rawOps[$path] ?? []) === ['filter']) {
                continue;
            }

            // Name the parameter as the client wrote it: the family base it used
            // (`rQ` when only the shorthand addressed the path), so the error source
            // points at what was sent rather than a normalised canonical form.
            $family = $rawFamilies[$path] ?? RelationshipQueriesProfile::FAMILY;
            throw new QueryParamUnrecognized($family . '[' . $path . ']');
        }
    }

    /**
     * The family base (`relatedQuery` or `rQ`) the client used to address each
     * `relatedQuery`/`rQ` path, so an error names the parameter as written rather than
     * normalising to the canonical family (core's structural errors do the same). The
     * canonical `relatedQuery` is recorded first, so a path addressed by BOTH families
     * is reported against the canonical one (the profile's canonical-wins rule), while
     * a path addressed only by the shorthand is reported against `rQ`.
     *
     * @return array<string, string> `path => family base`
     */
    private function rawPathFamilies(JsonApiRequestInterface $request): array
    {
        $families = [];
        foreach ([RelationshipQueriesProfile::FAMILY, RelationshipQueriesProfile::FAMILY_SHORTHAND] as $family) {
            $value = $request->getQueryParam($family);
            if (!\is_array($value)) {
                continue;
            }

            foreach (\array_keys($value) as $path) {
                $families[(string) $path] ??= $family;
            }
        }

        return $families;
    }

    /**
     * The raw op set per relatedQuery path across BOTH families (`relatedQuery` + `rQ`),
     * read straight off the raw `getQueryParam()` query param — NOT the parsed
     * `RelatedQuery`, which drops a `[page]` op. So a path with a `[page]` (or `[sort]`)
     * op is visible here even when core's parser ignored it, letting a `[page]`/`[sort]`
     * on a to-one be a 400 while a filter-only path passes. Each path's ops are sorted so
     * a filter-only path is exactly `['filter']`.
     *
     * @return array<string, list<string>> `path => sorted op keys`
     */
    private function rawPathOps(JsonApiRequestInterface $request): array
    {
        $ops = [];
        foreach ([RelationshipQueriesProfile::FAMILY, RelationshipQueriesProfile::FAMILY_SHORTHAND] as $family) {
            $value = $request->getQueryParam($family);
            if (!\is_array($value)) {
                continue;
            }

            foreach ($value as $path => $pathOps) {
                if (!\is_array($pathOps)) {
                    continue;
                }

                foreach (\array_keys($pathOps) as $op) {
                    $ops[(string) $path][(string) $op] = true;
                }
            }
        }

        $result = [];
        foreach ($ops as $path => $opSet) {
            $keys = \array_keys($opSet);
            \sort($keys);
            $result[$path] = $keys;
        }

        return $result;
    }

    /**
     * Snapshots each windowable relation's backing column value on `$parent` once,
     * keyed by column, so a relation can window from the original related set even
     * after a sibling relation sharing the column trimmed it in place. A column read
     * once is reused for every relation that shares it.
     *
     * @param list<RelationInterface> $relations
     *
     * @return array<string, mixed> `column => original value`
     */
    private function snapshotColumns(object $parent, array $relations): array
    {
        $snapshot = [];
        foreach ($relations as $relation) {
            $column = $relation->column() ?? $relation->name();
            if (!\array_key_exists($column, $snapshot)) {
                $snapshot[$column] = Accessor::get($parent, $column);
            }
        }

        return $snapshot;
    }

    /**
     * Wraps the windowed page in the container the relation's column expects: a
     * Doctrine `Collection`-typed property cannot take a raw array, so when the
     * column held a {@see \Doctrine\Common\Collections\Collection} the page is
     * wrapped in an {@see \Doctrine\Common\Collections\ArrayCollection}; an array
     * (the in-memory model) keeps the plain list. The snapshot is the column's
     * pre-window value, so it carries the container type to preserve.
     *
     * @param list<object> $items the page-1 items
     *
     * @return list<object>|\Doctrine\Common\Collections\Collection<int, object>
     */
    private function asContainer(array $items, mixed $snapshot): array|object
    {
        if (
            $snapshot instanceof \Doctrine\Common\Collections\Collection
            && \class_exists(\Doctrine\Common\Collections\ArrayCollection::class)
        ) {
            return new \Doctrine\Common\Collections\ArrayCollection($items);
        }

        return $items;
    }
}
