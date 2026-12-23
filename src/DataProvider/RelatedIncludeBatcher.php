<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Request\RelatedQuery;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\RelationshipPagination;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Serializer\DeclaresEagerLoadsInterface;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\RelationshipLinkageInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\Serializer\WindowedRelationshipLinkage;
use haddowg\JsonApiBundle\Serializer\WindowedRelationshipPagination;
use haddowg\JsonApiBundle\Server\ServerProvider;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;

/**
 * Loads every relation a read renders data for through the provider, so `included`
 * and linkage `data` hold exactly what the related endpoint returns, and so includes
 * do not N+1.
 *
 * It walks the document level by level, starting from the primary resources. At each
 * level it looks at every relation of the level's type:
 *
 *  - an **included** relation (explicit `?include` or a default include, within the
 *    root's depth cap and allowed paths) is loaded for the whole level in one
 *    {@see DataProviderInterface::fetchRelatedCollectionBatch()} call, and the walk
 *    descends into the loaded targets;
 *  - a relation that is not included but whose linkage `data` still renders (a
 *    `withData()` relation, a relation the load-state predicate reports as loaded, a
 *    Doctrine to-one, or one with no links to render instead) is loaded the same way
 *    when its provider scopes related reads, so its identifiers are scoped too, or
 *    when it has a default read order or a filter default, so they are the ones its
 *    endpoints serve. A to-many like that which this walk leaves lazy renders no data
 *    even if something loads it on the model later
 *    ({@see \haddowg\JsonApiBundle\Serializer\ProviderReadLoadState}). Any other
 *    monomorphic to-many whose collection the model has not loaded is batched too, so
 *    its linkage costs one query for the level rather than one per parent.
 *
 * A to-many with a paginator ({@see Server::linkagePaginator()}) loads only its first
 * page, at every level, read the way its related endpoint reads it
 * ({@see RelationshipWindowBatcher::firstPages()}), and the walk descends into that page
 * alone. A primary-level page the Relationship Queries window already supplies is used
 * as it is. The pages' pagination is read back through {@see pagination()}.
 *
 * Loaded relations reach core out of band through the relationship-linkage seams
 * ({@see preload()} returns the map): a to-many's members, and a scoped to-one's target
 * or none. Nothing is written onto the model. A computed (`extractUsing()`) relation's
 * value is supplied the same way, so its closure runs once per parent, and the objects it
 * returns load together when the document reads them past their id
 * ({@see LoadsRowsInterface}).
 *
 * Each relation loads through the provider that serves its related endpoint, routed by
 * {@see RelatedReadRouter}. A to-many loads in its default read order, the relation's
 * own `defaultSort()` else the related type's, and narrowed by the filter defaults its
 * related endpoint folds in, so its linkage lists the members its endpoints serve, in
 * their order. Reading a relation with no default read order and no filter default
 * straight off the model is allowed only when that equals what the provider would load:
 * the provider reports it unscoped
 * ({@see ScopesRelatedReadsInterface}), the author computes its value (an
 * `extractUsing()` closure, or a getter that is not an association, reported as
 * {@see RelatedBatch::computed()}), or no provider serves the related type.
 * Otherwise a relation that cannot be loaded through the provider (a polymorphic
 * to-many, or a column the provider cannot batch) throws a `\LogicException` rather than
 * render the unscoped value. A `MorphTo` target is checked against the provider of the
 * type it renders as. A `MorphTo` declared with `identifiedBy()` renders its linkage
 * from the stored pair. Its targets load by id through each type's provider when they
 * render, and for linkage alone only the guarded types load. A `MorphToMany` declared
 * with `identifiedBy()` renders its linkage from the stored pairs the same way: its
 * members load by id when they render, and for linkage alone each guarded type is
 * narrowed to the ids its provider admits. {@see disable()} turns off only
 * the optional batching of unscoped relations.
 *
 * Metadata is resolved on the request's own server, so a type registered only on a
 * named server is walked like any other.
 *
 * It also runs the eager-load pass for `on()` flattened attributes:
 * the to-one chains a resource declares via
 * {@see DeclaresEagerLoadsInterface::eagerLoadRelationshipPaths()} are loaded segment by
 * segment under the same rules, so a flattened attribute reads a scoped target (or
 * `null`) and does not N+1. The eager set is never expanded into `included`.
 */
final class RelatedIncludeBatcher
{
    /**
     * Process-wide switch for batching relations that are not scoped. When false those
     * relations render lazily (the N+1 the query-budget witnesses reveal); a scoped
     * relation is still loaded through its provider.
     *
     * @internal a test/diagnostic seam, not part of any contract
     */
    private bool $enabled = true;

    /**
     * The objects the document being prepared already renders as primary data or
     * loaded through a provider, keyed by object id. A to-one linkage pointing at one
     * of them discloses nothing new, so it needs no scoped load.
     *
     * @var array<int, true>
     */
    private array $known = [];

    /**
     * The scoped to-one targets the walk supplies out of band, keyed by parent object id
     * then relation name.
     *
     * @var array<int, array<string, ToOneRelationshipLinkage>>
     */
    private array $toOne = [];

    /**
     * The type each target of an identified `MorphTo` or `MorphToMany` renders as, keyed
     * by object id: its stored pair's type, since one class may serve several types and a
     * candidate's getType() need not tell them apart.
     *
     * @var array<int, string>
     */
    private array $typeOf = [];

    /**
     * The batches of unscoped, unordered to-manys, keyed by the parent type, related type
     * and backing column, with the parents each covered. Relations over the same
     * association load the same members, so they share one load.
     *
     * @var array<string, array{batch: RelatedBatch, parents: array<int, true>}>
     */
    private array $shared = [];

    /**
     * The Relationship Queries window pages already installed for the primary level.
     */
    private ?RelationshipLinkageInterface $windowed = null;

    /**
     * The first pages the walk cut, keyed by parent object id then relation name.
     *
     * @var array<int, array<string, RelationshipPagination>>
     */
    private array $pages = [];

    /**
     * The resources the last {@see preload()} walked below the primary level, keyed by
     * include path then type.
     *
     * @var array<string, array<string, list<object>>>
     */
    private array $levels = [];

    private readonly RelationshipWindowBatcher $windows;

    public function __construct(
        private readonly DataProviderRegistry $providers,
        private readonly TypeMetadataResolver $types,
        private readonly ServerProvider $servers,
        private readonly RelatedReadRouter $router,
        private readonly IdentifiedTargetGuard $guard,
        private readonly RelationCriteriaFactory $relationCriteria = new RelationCriteriaFactory(),
        ?RelationshipWindowBatcher $windows = null,
    ) {
        $this->windows = $windows ?? new RelationshipWindowBatcher($providers, $types, $relationCriteria, $router);
    }

    /**
     * The pagination of every first page the last {@see preload()} cut, or `null` when
     * it cut none.
     */
    public function pagination(): ?WindowedRelationshipPagination
    {
        return $this->pages === [] ? null : new WindowedRelationshipPagination($this->pages);
    }

    /**
     * The resources the last {@see preload()} walked below the primary level, keyed by
     * include path (`crew`, `ships.crew`) then the type they render as. They are the
     * parents whose relations an included resource renders at that path.
     *
     * @return array<string, array<string, list<object>>>
     */
    public function includedLevels(): array
    {
        return $this->levels;
    }

    /**
     * @internal
     */
    public function disable(): void
    {
        $this->enabled = false;
    }

    /**
     * @internal
     */
    public function enable(): void
    {
        $this->enabled = true;
    }

    /**
     * Loads the relations the read of `$entities` (all of `$type`) renders data for,
     * and returns the to-many linkage to supply out-of-band, keyed by parent object and
     * relation name (`null` when there is none).
     *
     * `$server` is the server the request runs on. When omitted it is resolved from the
     * request's `_jsonapi_server` attribute. `$windowed` supplies the Relationship
     * Queries pages already windowed for the primary resources: those pages are what
     * renders, so the walk descends into them instead of loading the relation again.
     *
     * @param iterable<object> $entities
     *
     * @throws \LogicException when a relation whose data renders cannot be loaded through
     *                         its scoping provider
     */
    public function preload(
        iterable $entities,
        string $type,
        JsonApiRequestInterface $request,
        ?Server $server = null,
        ?RelationshipLinkageInterface $windowed = null,
    ): ?WindowedRelationshipLinkage {
        return $this->preloadGrouped([$type => $this->materialize($entities)], $request, $server, $windowed);
    }

    /**
     * {@see preload()} for primary resources of several types (a polymorphic related
     * page), keyed by type. Each type's tree follows its own include safeguards, except
     * that with `$candidateTypes`, the types the page may hold, the depth cap is the
     * smallest of theirs, as core renders such a page.
     *
     * @param array<string, list<object>> $entitiesByType
     * @param list<string>|null           $candidateTypes
     *
     * @throws \LogicException when a relation whose data renders cannot be loaded through
     *                         its scoping provider
     */
    public function preloadGrouped(array $entitiesByType, JsonApiRequestInterface $request, ?Server $server = null, ?RelationshipLinkageInterface $windowed = null, ?array $candidateTypes = null): ?WindowedRelationshipLinkage
    {
        $server ??= $this->servers->get($this->serverName($request));
        $unionDepth = $candidateTypes === null ? false : $this->smallestMaxDepth($candidateTypes, $server);

        $this->windowed = $windowed;
        $this->known = [];
        $this->toOne = [];
        $this->typeOf = [];
        $this->shared = [];
        $this->pages = [];
        $this->levels = [];
        $this->windows->forget();
        foreach ($entitiesByType as $entities) {
            $this->remember($entities);
        }

        $linkages = [];
        foreach ($entitiesByType as $type => $entities) {
            $entities = $this->unique($entities);
            if ($entities === [] || !$server->hasSerializerFor($type)) {
                continue;
            }

            // The include safeguards are a property of the root
            // resource: its depth cap and allowed paths hold for the whole tree.
            $rootSerializer = $server->serializerFor($type);
            $maxDepth = $unionDepth === false ? $this->effectiveMaxDepth($rootSerializer, $server) : $unionDepth;
            $allowedPaths = $rootSerializer instanceof IncludeControlsInterface
                ? $rootSerializer->getAllowedIncludePaths()
                : null;

            $this->walkLevel($server, $entities, $type, $request, '', $maxDepth, $allowedPaths, $linkages);
        }

        return $this->linkage($linkages);
    }

    /**
     * The to-one target the related endpoint renders for `$relation` on `$parent`: the
     * one the parent holds, or `null` when the related type's scope hides it.
     *
     * @throws \LogicException when the relation cannot be loaded through its scoping provider
     */
    public function scopeToOne(Server $server, string $type, object $parent, RelationInterface $relation, JsonApiRequestInterface $request): ?object
    {
        $this->reset();
        $linkages = [];

        return $this->loadRelation($server, $type, [$parent], $relation, $request, false, true, $linkages)[0] ?? null;
    }

    /**
     * The scoped linkage of `$relation` on a single `$parent` for its relationship
     * endpoint (a to-one, or a polymorphic relation), or `null` when it is not scoped.
     *
     * @throws \LogicException when the relation cannot be loaded through its scoping provider
     */
    public function scopeRelationship(Server $server, string $type, object $parent, RelationInterface $relation, JsonApiRequestInterface $request): ?WindowedRelationshipLinkage
    {
        $this->reset();
        $linkages = [];
        $this->loadRelation($server, $type, [$parent], $relation, $request, false, false, $linkages);

        return $this->linkage($linkages);
    }

    /**
     * The scoped to-one targets of the `on()` chains `$entity` declares, for hydrating a
     * write: a flattened attribute is written onto the target its related endpoint
     * serves, and a hidden one is missing. The relations in `$skip` were just set from
     * the request body, so their new value is kept; the hops below them are still scoped.
     *
     * @param list<string> $skip
     *
     * @throws \LogicException when a hop cannot be loaded through its scoping provider
     */
    public function scopeEagerLoads(Server $server, string $type, object $entity, JsonApiRequestInterface $request, array $skip = []): ?WindowedRelationshipLinkage
    {
        $this->reset();
        if (!$server->hasSerializerFor($type)) {
            return null;
        }

        $loaded = [];
        foreach ($skip as $name) {
            $relation = $this->types->relationNamedIncludingHidden($server, $type, $name);
            // An `on()` chain never crosses an inverse relation, whose parent holds no members.
            if ($relation !== null && !RelatedReadRouter::isInverse($relation)) {
                $loaded[$name] = $this->readTargets([$entity], $relation, $request);
            }
        }

        $linkages = [];
        $this->eagerLoad($server, $server->serializerFor($type), [$entity], $type, $request, $loaded, $linkages);

        return $this->linkage($linkages);
    }

    private function reset(): void
    {
        $this->known = [];
        $this->toOne = [];
        $this->typeOf = [];
        $this->shared = [];
        $this->pages = [];
        $this->levels = [];
        $this->windowed = null;
    }

    /**
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     */
    private function linkage(array $linkages): ?WindowedRelationshipLinkage
    {
        return $linkages === [] && $this->toOne === [] ? null : new WindowedRelationshipLinkage($linkages, $this->toOne);
    }

    /**
     * One level of the walk: the eager pass, then every rendered relation of `$type`
     * over `$entities`, descending into the targets of the included ones.
     *
     * @param list<object>                                   $entities
     * @param list<string>|null                              $allowedPaths
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     */
    private function walkLevel(
        Server $server,
        array $entities,
        string $type,
        JsonApiRequestInterface $request,
        string $basePath,
        ?int $maxDepth,
        ?array $allowedPaths,
        array &$linkages,
    ): void {
        if ($entities === [] || !$server->hasSerializerFor($type)) {
            // A type the server cannot serialize renders no relationships at all.
            return;
        }

        if ($basePath !== '') {
            $this->levels[$basePath][$type] = $this->unique([...$this->levels[$basePath][$type] ?? [], ...$entities]);
        }

        $serializer = $server->serializerFor($type);

        // Relations already loaded at this level, keyed by name, holding their targets,
        // so an eager relation that is also included loads once.
        $loaded = [];

        $this->eagerLoad($server, $serializer, $entities, $type, $request, $loaded, $linkages);

        $relations = $this->types->readableRelationsFor($server, $type, $request);
        if ($relations === []) {
            return;
        }

        $resource = $this->types->resourceFor($server, $type);
        $defaults = $resource === null
            ? []
            : \array_flip($resource->getDefaultIncludedRelationships($entities[0]));

        foreach ($relations as $relation) {
            $name = $relation->name();
            $childPath = $basePath === '' ? $name : $basePath . '.' . $name;

            // A relation the authorizer withholds renders no data, so it is neither loaded
            // nor computed for those parents.
            $readable = RelatedReadRouter::readableParents($server, $entities, $relation, $request);
            if ($readable === []) {
                continue;
            }

            $windowedTargets = $basePath === '' ? $this->windowedTargets($entities, $relation, $request) : null;
            if ($windowedTargets !== null) {
                $loaded[$name] = $windowedTargets;
            }

            if ($this->isIncluded($relation, $request, $entities[0], $basePath, $childPath, $defaults, $maxDepth, $allowedPaths)) {
                $targets = $loaded[$name]
                    ?? $this->loadRelation($server, $type, $readable, $relation, $request, true, true, $linkages, firstPage: true, root: $basePath === '');
                $loaded[$name] = $targets;

                $this->descend($server, $relation, $targets, $request, $childPath, $maxDepth, $allowedPaths, $linkages);

                continue;
            }

            if (isset($loaded[$name]) || !self::rendersField($request, $type, $relation)) {
                continue;
            }

            // Linkage only: load the parents whose relationship data renders anyway, and
            // leave the deferred ones (links only) untouched so the document keeps its shape.
            $rendering = \array_values(\array_filter(
                $readable,
                fn(object $entity): bool => $this->rendersLinkageData($server, $entity, $relation),
            ));
            if ($rendering !== []) {
                $this->loadRelation($server, $type, $rendering, $relation, $request, false, false, $linkages, linkageOnly: true, firstPage: true, root: $basePath === '');
            }
        }
    }

    /**
     * The members of a primary-level to-many the Relationship Queries window already
     * supplies, or `null` when it is not windowed.
     *
     * @param list<object> $entities
     *
     * @return list<object>|null
     */
    private function windowedTargets(array $entities, RelationInterface $relation, JsonApiRequestInterface $request): ?array
    {
        if ($this->windowed === null || !$relation->isToMany()) {
            return null;
        }

        // The window covers every parent whose linkage renders, so a parent it left out
        // renders links only and needs nothing loaded.
        $targets = [];
        $windowed = false;
        foreach ($entities as $entity) {
            $linkage = $this->windowed->linkageForRelationship($entity, $relation, $request);
            if ($linkage === null) {
                continue;
            }
            $windowed = true;

            if (\is_iterable($linkage->data)) {
                foreach ($linkage->data as $member) {
                    if (\is_object($member)) {
                        $targets[] = $member;
                    }
                }
            }
        }

        if (!$windowed) {
            return null;
        }

        $targets = $this->unique($targets);
        $this->remember($targets);

        return $targets;
    }

    /**
     * Loads `$relation` across `$entities` and returns the loaded targets (for the next
     * level), recording to-many linkage in `$linkages` and writing to-one values.
     *
     * `$included` marks a relation whose targets render in `included`; `$descends` marks
     * one whose targets the walk continues into. Either needs the targets back even when
     * the relation is left lazy. `$linkageOnly` marks a relation of a document level that
     * renders linkage data without being included: an unscoped to-many like that is
     * batched for the parents whose collection the model has not loaded yet.
     * `$firstPage` marks a relation a document renders: a paginated to-many is then cut
     * to its first page ({@see Server::linkagePaginator()}), and `$root` says it is a
     * relation of the primary resources.
     *
     * @param list<object>                                   $entities
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     *
     * @return list<object>
     */
    private function loadRelation(
        Server $server,
        string $type,
        array $entities,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        bool $included,
        bool $descends,
        array &$linkages,
        bool $linkageOnly = false,
        bool $firstPage = false,
        bool $root = false,
    ): array {
        // A paginated to-many a document renders holds its first page, read the way its
        // related endpoint reads it.
        if ($firstPage && $relation->isToMany() && !RelatedReadRouter::identifiesMembers($relation)) {
            $loadComputed = $this->router->isComputed($relation)
                && ($this->router->readsComputedTargets($server, $relation, $included || $descends) || $this->readsThroughProvider($server, $relation));
            $identifiersOnly = !$included && !$descends && $this->rendersIdentifiersOnly($server, $relation);
            $targets = $this->loadFirstPages($server, $type, $entities, $relation, $request, $root, $linkages, $loadComputed, $identifiersOnly);
            if ($targets !== null) {
                return $targets;
            }
        }

        // Its linkage renders from the stored pair. A read of the targets loads them all;
        // otherwise only the guarded types load, so their pairs are checked.
        if ($relation instanceof MorphTo && $relation->storesIdentifiers()) {
            if ($included || $descends) {
                return $this->loadIdentified($server, $type, $entities, $relation, $request);
            }

            // A pair holding a primary key is translated to its wire id even when its type
            // isn't loaded.
            $guarded = $this->guard->guardedTypes($relation, $this->serverName($request));
            if ($guarded !== [] || $this->router->translatesStoredKeys($relation)) {
                $this->loadIdentified($server, $type, $entities, $relation, $request, $this->translatedRendersMeta($server, $relation) ? null : $guarded);
            }

            return [];
        }

        // A queried relation renders no linkage in a document that holds its parent, and
        // can't be included, so nothing reads it here.
        if (RelatedReadRouter::identifiesMembers($relation) && $relation->isQueried()) {
            return [];
        }

        // Its linkage renders from the stored pairs. A read of the members loads them all;
        // otherwise each guarded type is narrowed to the ids its provider admits.
        if (RelatedReadRouter::identifiesMembers($relation)) {
            return $this->loadIdentifiedMembers($server, $type, $entities, $relation, $request, $included || $descends || $this->translatedRendersMeta($server, $relation), $linkages, $firstPage, $root);
        }

        // An extractUsing() relation's closure picks its candidates. Into a scoped type the
        // scope still decides which of them exist, so they are narrowed through the router;
        // otherwise they render as the closure returns them. A pivot
        // belongsToMany is not computed: the provider's pivot query is what it serves.
        if ($this->router->isComputed($relation)) {
            return $this->loadComputed($server, $type, $entities, $relation, $request, $this->router->readsComputedTargets($server, $relation, $included || $descends), $descends, $linkages);
        }

        $relatedTypes = $relation->relatedTypes();
        $scoped = $this->isScoped($relation);

        if (\count($relatedTypes) !== 1) {
            if (!$relation->isToMany()) {
                return $this->loadPolymorphicToOne($server, $entities, $relation, $request, $descends);
            }

            if (!$scoped) {
                return $descends ? $this->readTargets($entities, $relation, $request) : [];
            }

            // A polymorphic to-many reaching a scoped type renders its members narrowed per
            // member type to the rows each scoped type's provider admits.
            $targets = [];
            foreach ($this->router->admitMembers($server, $entities, $relation, $request) as $index => $members) {
                $linkages[\spl_object_id($entities[$index])][$relation->name()] = new RelationshipLinkage($members);
                foreach ($members as $member) {
                    $targets[] = $member;
                }
            }
            $targets = $this->unique($targets);
            $this->remember($targets);

            return $targets;
        }

        $relatedType = $relatedTypes[0];

        // Core renders no data for a related type the server cannot serialize.
        if (!$server->hasSerializerFor($relatedType)) {
            return [];
        }

        // A to-one rendered for its linkage alone renders from a projection of the related
        // id column when its provider offers one, so no target loads.
        if (!$included && !$descends && $this->projectsToOne($server, $type, $entities, $relation, $relatedType, $request)) {
            return [];
        }

        // A relation with a default read order or a filter default loads through the
        // provider too, so its linkage renders the members its endpoints serve, in their
        // order, rather than the model's.
        $ordered = $this->readsThroughProvider($server, $relation);
        $linkageBatch = $linkageOnly && $this->batchesLinkage($relation);
        if (!$this->providers->supportsType($relatedType) || (!$scoped && !$ordered && (!$this->enabled || (!$included && !$linkageBatch)))) {
            return $descends ? $this->readTargets($entities, $relation, $request) : [];
        }

        // An unscoped to-many rendered for its linkage alone would otherwise read each
        // parent's collection off the model, one query per parent. A collection the model
        // already holds costs nothing to read, so only the rest are batched.
        if (!$scoped && !$ordered && $linkageBatch) {
            $entities = \array_values(\array_filter(
                $entities,
                // A pivot belongsToMany's members sit behind its association entity, so
                // the model never holds them under the relation's name.
                fn(object $entity): bool => $this->router->isPivot($relation) || !$this->isLoadedOnModel($server, $entity, $relation),
            ));
            if ($entities === []) {
                return [];
            }
        }

        // A scoped to-one that is empty, or points at an object this document already
        // renders, discloses nothing the scope would hide, so only the rest is loaded.
        $targets = [];
        if ($scoped && !$relation->isToMany()) {
            // A related provider that batches the page is the source of every target,
            // so it is asked for all of them, whatever the model holds.
            $batch = $this->router->relatedProviderBatch($type, $entities, $relation, $this->includeCriteria($server, $relation, $request), $request, $server);
            if ($batch !== null) {
                return $this->fill($server, $type, $entities, $relation, true, [], $batch, $linkages);
            }

            $pending = [];
            foreach ($entities as $entity) {
                $target = Accessor::get($entity, $relation->column() ?? $relation->name());
                if (!\is_object($target)) {
                    continue;
                }
                if (isset($this->known[\spl_object_id($target)])) {
                    $targets[] = $target;

                    continue;
                }
                $pending[] = $entity;
            }

            $entities = $pending;
            if ($entities === []) {
                return $descends ? $this->unique($targets) : [];
            }
        }

        $batch = !$scoped && !$ordered && $this->batchesLinkage($relation)
            ? $this->sharedBatch($server, $type, $entities, $relation, $request)
            : $this->router->batch($server, $type, $entities, $relation, $this->includeCriteria($server, $relation, $request), $request);

        if (!$batch->isSupported()) {
            if ($scoped && !$batch->isComputed()) {
                throw $this->refused($type, $relation, 'its provider cannot batch-load it (not a single-identifier association)');
            }

            return $descends ? $this->unique([...$targets, ...$this->readTargets($entities, $relation, $request)]) : [];
        }

        return $this->fill($server, $type, $entities, $relation, $scoped, $targets, $batch, $linkages);
    }

    /**
     * Supplies a to-one's linkage over `$entities` from its provider's projection of the
     * related id column ({@see ProjectsLinkageInterface}), and says whether it did. It
     * doesn't when the relation reads through a foreign key, resolves identifier meta, or
     * reaches a type whose rows are gated one by one or whose serializer renders meta of
     * its own, since each of those needs the targets.
     *
     * @param list<object> $entities
     */
    private function projectsToOne(Server $server, string $type, array $entities, RelationInterface $relation, string $relatedType, JsonApiRequestInterface $request): bool
    {
        if ($relation->isToMany() || $entities === [] || !$this->providers->supportsType($relatedType)) {
            return false;
        }

        $provider = $this->providers->forType($relatedType);
        if (!$provider instanceof ProjectsLinkageInterface || $this->router->readsByForeignKey($relation) || $this->router->isComputed($relation)) {
            return false;
        }
        if (($relation instanceof \haddowg\JsonApi\Resource\Field\AbstractRelationValue && $relation->resolvesIdentifierMeta())
            || $this->guard->gatesRows($relation, $relatedType, $this->serverName($request))
            || !self::rendersNoMeta($server->serializerFor($relatedType))) {
            return false;
        }

        $projected = $provider->projectToOneLinkage($type, $entities, $relation, $relatedType, $request);
        if ($projected === null) {
            return false;
        }

        foreach ($entities as $entity) {
            $wireId = $projected[\spl_object_id($entity)] ?? null;
            $this->toOne[\spl_object_id($entity)][$relation->name()] = $wireId === null
                ? ToOneRelationshipLinkage::none()
                : ToOneRelationshipLinkage::identified(new IdentifiedMember($relatedType, $wireId));
        }

        return true;
    }

    /**
     * Whether a monomorphic to-many's linkage renders the same from its members'
     * identifiers alone: it resolves no identifier meta, reads no pivot row, computes no
     * value, and its related serializer renders no meta of its own.
     */
    private function rendersIdentifiersOnly(Server $server, RelationInterface $relation): bool
    {
        $relatedTypes = $relation->relatedTypes();
        if (!$relation->isToMany() || \count($relatedTypes) !== 1 || !$server->hasSerializerFor($relatedTypes[0])) {
            return false;
        }

        // Only a type whose provider keeps its rows under another key gains from it.
        if ($this->providers->storedKeyTranslatorFor($relatedTypes[0]) === null) {
            return false;
        }

        return !($relation instanceof \haddowg\JsonApi\Resource\Field\AbstractRelationValue && $relation->resolvesIdentifierMeta())
            && (!$this->router->isPivot($relation) || self::rendersPivotFromRow($relation))
            && !$this->router->isComputed($relation)
            && self::rendersNoMeta($server->serializerFor($relatedTypes[0]));
    }

    /**
     * Whether a pivot relation's `meta.pivot` renders the same from a member's stored pivot
     * values alone: no field reads through a hook, whose closure gets the member, none is
     * shown or hidden by a predicate, which may read the member, and no additional
     * properties ride the row.
     */
    private static function rendersPivotFromRow(RelationInterface $relation): bool
    {
        if (!$relation instanceof \haddowg\JsonApi\Resource\Field\BelongsToMany || $relation->pivotAdditionalProperties() !== null || PivotFields::readsThroughHook($relation)) {
            return false;
        }

        foreach ($relation->pivotFields() as $field) {
            if ($field instanceof \haddowg\JsonApi\Resource\Field\AbstractFieldValue && $field->hasConditionalReadVisibility()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a type whose stored pairs `$relation` translates renders meta of its own,
     * which a translated pair can't carry without its row, so the rows load.
     */
    private function translatedRendersMeta(Server $server, RelationInterface $relation): bool
    {
        foreach ($relation->relatedTypes() as $relatedType) {
            if ($server->hasSerializerFor($relatedType)
                && !self::rendersNoMeta($server->serializerFor($relatedType))
                && $this->router->storedWireIds($relation, $relatedType, []) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$serializer` renders no meta of its own for a resource, so its linkage
     * renders the same without the object.
     */
    private static function rendersNoMeta(SerializerInterface $serializer): bool
    {
        return $serializer instanceof AbstractResource
            && (new \ReflectionMethod($serializer, 'getMeta'))->getDeclaringClass()->getName() === AbstractResource::class;
    }

    /**
     * Cuts a to-many `$relation` to its first page for each of `$entities` and supplies
     * each page's members and pagination, returning the loaded targets, or `null` when the
     * relation has no page to cut ({@see RelationshipWindowBatcher::firstPages()}).
     *
     * @param list<object>                                   $entities
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     *
     * @return list<object>|null
     */
    private function loadFirstPages(Server $server, string $type, array $entities, RelationInterface $relation, JsonApiRequestInterface $request, bool $root, array &$linkages, bool $loadComputed = false, bool $identifiersOnly = false): ?array
    {
        $relatedTypes = $relation->relatedTypes();
        if ($relatedTypes === [] || (\count($relatedTypes) === 1 && !$server->hasSerializerFor($relatedTypes[0]))) {
            return null;
        }

        $pages = $this->windows->firstPages($server, $type, $entities, $relation, $request, root: $root, loadComputed: $loadComputed, identifiersOnly: $identifiersOnly);
        if ($pages === null) {
            return null;
        }

        $targets = [];
        foreach ($pages as $objectId => $page) {
            $linkages[$objectId][$relation->name()] = new RelationshipLinkage($page['items']);
            if ($page['page'] !== null) {
                $this->pages[$objectId][$relation->name()] = $page['page'];
            }
            foreach ($page['items'] as $item) {
                // A member returned by identifier is no row the walk can render or descend into.
                if (!$item instanceof IdentifiedMember) {
                    $targets[] = $item;
                }
            }
        }

        $targets = $this->unique($targets);
        $this->remember($targets);

        return $targets;
    }

    /**
     * The batch of an unscoped, unordered to-many over `$entities`, reusing one an earlier
     * relation over the same association loaded for all of them. Nothing narrows or
     * orders such a load, so it holds the members the model would.
     *
     * @param list<object> $entities
     */
    private function sharedBatch(Server $server, string $type, array $entities, RelationInterface $relation, JsonApiRequestInterface $request): RelatedBatch
    {
        $key = $type . "\0" . $relation->relatedTypes()[0] . "\0" . (RelatedReadRouter::isInverse($relation) ? "\0inverse\0" . $relation->name() : ($relation->column() ?? $relation->name()));
        $shared = $this->shared[$key] ?? null;
        if ($shared !== null && \array_diff_key(\array_flip(\array_map(\spl_object_id(...), $entities)), $shared['parents']) === []) {
            return $shared['batch'];
        }

        $batch = $this->router->batch($server, $type, $entities, $relation, $this->includeCriteria($server, $relation, $request), $request);
        if ($batch->isSupported()) {
            $parents = [];
            foreach ($entities as $entity) {
                $parents[\spl_object_id($entity)] = true;
            }
            $this->shared[$key] = ['batch' => $batch, 'parents' => $parents];
        }

        return $batch;
    }

    /**
     * Supplies a computed (`extractUsing()`) relation for `$entities`: each closure's value
     * is read once per operation ({@see RelatedReadRouter::computedValue()}) and core
     * renders it without running the closure again.
     *
     * A relation into a scoped type, or with a default read order or a filter default, is
     * read through the router: its members are narrowed to the rows the scope admits and
     * read in that order. Lazy collections a closure returns whole load together, since
     * rendering iterates them. With `$reads` the objects the closures returned are then
     * loaded together too ({@see RelatedReadRouter::loadRows()}), and one whose row no
     * longer exists renders as none: `null` for a to-one, left out of a to-many.
     *
     * @param list<object>                                   $entities
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     *
     * @return list<object>
     */
    private function loadComputed(Server $server, string $type, array $entities, RelationInterface $relation, JsonApiRequestInterface $request, bool $reads, bool $descends, array &$linkages): array
    {
        $ordered = $this->readsThroughProvider($server, $relation);
        if ($this->isScoped($relation) || $ordered) {
            // Ordering or filtering the members in memory reads them past their id.
            $batch = $this->router->batch($server, $type, $entities, $relation, $this->includeCriteria($server, $relation, $request), $request, $reads || $ordered);

            return $this->fill($server, $type, $entities, $relation, true, [], $batch, $linkages);
        }

        $values = [];
        foreach ($entities as $index => $entity) {
            $values[$index] = $this->router->computedValue($entity, $relation, $request);
        }

        // Rendering a lazy collection iterates it, so the collections load together first.
        $this->router->loadCollections($server, $relation, \array_values($values));

        $rows = [];
        foreach ($values as $value) {
            foreach (self::computedRows($value) as $row) {
                $rows[\spl_object_id($row)] = $row;
            }
        }

        $missing = [];
        if ($reads && $rows !== []) {
            $missing = $rows;
            foreach ($this->router->loadRows($server, $relation, \array_values($rows)) as $row) {
                unset($missing[\spl_object_id($row)]);
            }
        }

        $targets = [];
        $polymorphic = \count($relation->relatedTypes()) !== 1;
        foreach ($entities as $index => $entity) {
            $value = $values[$index];
            $objectId = \spl_object_id($entity);

            if (!$relation->isToMany()) {
                if (\is_object($value) && isset($missing[\spl_object_id($value)])) {
                    $this->toOne[$objectId][$relation->name()] = ToOneRelationshipLinkage::none();

                    continue;
                }

                // A polymorphic target of no declared type renders `data: null`, as an empty one
                // does, so it is supplied as none.
                $this->toOne[$objectId][$relation->name()] = $polymorphic && (!\is_object($value) || $relation->resolveSerializer($value, $server) === null)
                    ? ToOneRelationshipLinkage::none()
                    : ToOneRelationshipLinkage::to($value);
                if (\is_object($value) && !\is_iterable($value)) {
                    $targets[] = $value;
                }

                continue;
            }

            if ($missing !== [] && \is_iterable($value) && !RelatedReadRouter::isLazyCollection($value)) {
                $kept = [];
                foreach ($value as $member) {
                    if (!\is_object($member) || !isset($missing[\spl_object_id($member)])) {
                        $kept[] = $member;
                    }
                }
                $value = $kept;
            }
            $linkages[$objectId][$relation->name()] = new RelationshipLinkage($value);

            if ($descends && \is_iterable($value)) {
                foreach ($value as $member) {
                    if (\is_object($member)) {
                        $targets[] = $member;
                    }
                }
            }
        }

        if (!$descends) {
            return [];
        }

        $targets = $this->unique($targets);
        $this->remember($targets);

        return $targets;
    }

    /**
     * The objects a computed relation's value holds: the value itself for a to-one, or the
     * members of a to-many. A lazy collection returned whole yields none, so it isn't
     * initialised here.
     *
     * @return list<object>
     */
    private static function computedRows(mixed $value): array
    {
        if (!\is_iterable($value)) {
            return \is_object($value) ? [$value] : [];
        }

        if (RelatedReadRouter::isLazyCollection($value)) {
            return [];
        }

        $rows = [];
        foreach ($value as $member) {
            if (\is_object($member)) {
                $rows[] = $member;
            }
        }

        return $rows;
    }

    /**
     * Supplies a loaded batch to core: each parent's to-many linkage, or its to-one
     * target when the relation is scoped.
     *
     * @param list<object>                                   $entities
     * @param list<object>                                   $targets
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     *
     * @return list<object>
     */
    private function fill(Server $server, string $type, array $entities, RelationInterface $relation, bool $scoped, array $targets, RelatedBatch $batch, array &$linkages): array
    {
        $serializer = $server->serializerFor($type);

        foreach ($entities as $entity) {
            $items = $this->itemsOf($batch->for($serializer->getId($entity)));

            if ($relation->isToMany()) {
                $linkages[\spl_object_id($entity)][$relation->name()] = new RelationshipLinkage($items);
            } elseif ($scoped) {
                $this->toOne[\spl_object_id($entity)][$relation->name()] = isset($items[0])
                    ? ToOneRelationshipLinkage::to($items[0])
                    : ToOneRelationshipLinkage::none();
            }

            foreach ($items as $item) {
                $targets[] = $item;
            }
        }

        $targets = $this->unique($targets);
        $this->remember($targets);

        return $targets;
    }

    /**
     * Scopes a polymorphic to-one per parent: each target is checked against the
     * provider of the type it renders as, which hides it (`none()`) when its scope
     * excludes it.
     *
     * @param list<object> $entities
     *
     * @return list<object>
     */
    private function loadPolymorphicToOne(Server $server, array $entities, RelationInterface $relation, JsonApiRequestInterface $request, bool $descends): array
    {
        $targets = [];
        foreach ($entities as $entity) {
            $target = $relation->readValue($entity, $request);
            if (!\is_object($target)) {
                continue;
            }

            $serializer = $relation->resolveSerializer($target, $server);
            if ($serializer === null) {
                continue;
            }

            $targetType = $serializer->getType($target);
            if (isset($this->known[\spl_object_id($target)]) || !$this->router->isScopedType($targetType, $relation)) {
                $targets[] = $target;

                continue;
            }

            $visible = $this->providers->forType($targetType)
                ->relatedToOneMatches($targetType, $target, $relation, $this->plainIncludeCriteria($request), $request);
            $this->toOne[\spl_object_id($entity)][$relation->name()] = $visible
                ? ToOneRelationshipLinkage::to($target)
                : ToOneRelationshipLinkage::none();
            if ($visible) {
                $targets[] = $target;
            }
        }

        $targets = $this->unique($targets);
        $this->remember($targets);

        return $descends ? $targets : [];
    }

    /**
     * Loads the targets of a `MorphTo` declared with `identifiedBy()` from the parents'
     * stored pairs, one query per type through that type's provider, and supplies each
     * parent's target, or none when the provider's scope hides it.
     * With `$types`, only those types load and the rest keep their pairs. Otherwise a
     * type no provider serves is left to core, which reads the relation's usual value.
     *
     * @param list<object>      $entities
     * @param list<string>|null $types
     *
     * @return list<object>
     */
    private function loadIdentified(Server $server, string $type, array $entities, MorphTo $relation, JsonApiRequestInterface $request, ?array $types = null): array
    {
        $targets = [];
        $unloaded = [];
        foreach ($this->router->identifiedTargets($server, $type, $relation, $entities, $request, $types) as $index => $identified) {
            if ($identified === null) {
                continue;
            }

            if (!$identified['loaded']) {
                if ($identified['id'] !== null) {
                    $this->toOne[\spl_object_id($entities[$index])][$relation->name()] = ToOneRelationshipLinkage::identified(new IdentifiedMember($identified['type'], $identified['id']));
                }
                if ($types === null) {
                    $target = $relation->readValue($entities[$index], $request);
                    if (\is_object($target)) {
                        $unloaded[] = $target;
                        $this->typeOf[\spl_object_id($target)] = $identified['type'];
                    }
                }

                continue;
            }

            $target = $identified['target'];
            $this->toOne[\spl_object_id($entities[$index])][$relation->name()] = match (true) {
                $target === null => ToOneRelationshipLinkage::none(),
                // A translated pair renders its wire id rather than the stored key.
                $identified['id'] !== null => ToOneRelationshipLinkage::identified(new IdentifiedMember($identified['type'], $identified['id'], $target)),
                default => ToOneRelationshipLinkage::to($target),
            };
            if ($target !== null) {
                $targets[] = $target;
                $this->typeOf[\spl_object_id($target)] = $identified['type'];
            }
        }

        $targets = $this->unique([...$targets, ...$unloaded]);
        $this->remember($targets);

        return $targets;
    }

    /**
     * Supplies each parent's members of a `MorphToMany` declared with `identifiedBy()`:
     * with `$load` every member's row, loaded one query per type, and otherwise the
     * pairs of each guarded type its provider admits. A relation declared with
     * `identifiedByRows()` is always supplied, its rows read for the whole page at once.
     * Otherwise, with no guarded type and nothing to load, core renders the pairs as
     * stored.
     *
     * @param list<object>                                   $entities
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     *
     * @return list<object>
     */
    private function loadIdentifiedMembers(Server $server, string $type, array $entities, MorphToMany $relation, JsonApiRequestInterface $request, bool $load, array &$linkages, bool $firstPage = false, bool $root = false): array
    {
        $paginator = $firstPage ? $server->linkagePaginator($relation) : null;

        // A closure relation's linkage renders from the closure unless a type is guarded or
        // it is cut to a page; a declared one is read for the whole page, so no parent
        // loads its rows alone.
        if ($paginator === null && !$load && $relation->linkRowFields() === null && $this->guard->guardedMemberTypes($relation) === [] && !$this->router->translatesStoredKeys($relation)) {
            return [];
        }

        $pageRequest = RelationshipPagination::firstPageRequest($request);
        $paginator = $paginator?->resolve($pageRequest);
        $counted = $paginator !== null && !$paginator instanceof CursorPaginator
            && ($paginator->wantsCount() || ($root && $relation->isCountable() && $request->countsRelationship($relation->name())));
        $queryString = (new RelatedQuery())->toPlainQueryString(counted: $counted && $paginator !== null && !$paginator->wantsCount());
        $criteria = $paginator === null ? null : new CollectionCriteria(
            new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: $pageRequest->getPagination()),
            window: $paginator->window($pageRequest),
            wantsCount: $counted,
            request: $pageRequest,
        );

        $targets = [];
        foreach ($this->router->identifiedPages($server, $type, $relation, $entities, $request, $load, $criteria) as $index => $result) {
            $members = [];
            foreach ($result->items as $member) {
                if ($member instanceof IdentifiedMember) {
                    $members[] = $member;
                }
            }

            $objectId = \spl_object_id($entities[$index]);
            $linkages[$objectId][$relation->name()] = new RelationshipLinkage($members);
            if ($paginator !== null) {
                $this->pages[$objectId][$relation->name()] = RelationshipPagination::firstPage($paginator, $pageRequest, $members, $result, $counted, $queryString);
            }
            foreach ($members as $member) {
                if ($member->target !== null) {
                    $targets[] = $member->target;
                    $this->typeOf[\spl_object_id($member->target)] = $member->type;
                }
            }
        }

        $targets = $this->unique($targets);
        $this->remember($targets);

        return $targets;
    }

    /**
     * Continues the walk into an included relation's targets, grouped by their type (a
     * polymorphic relation's targets span several).
     *
     * @param list<object>                                   $targets
     * @param list<string>|null                              $allowedPaths
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     */
    private function descend(
        Server $server,
        RelationInterface $relation,
        array $targets,
        JsonApiRequestInterface $request,
        string $childPath,
        ?int $maxDepth,
        ?array $allowedPaths,
        array &$linkages,
    ): void {
        foreach ($this->groupByType($server, $relation, $targets) as $targetType => $group) {
            $this->walkLevel($server, $group, $targetType, $request, $childPath, $maxDepth, $allowedPaths, $linkages);
        }
    }

    /**
     * The eager-load pass (load-not-render) for the `on()` chains the
     * serializer declares, walked segment by segment. A shared prefix loads once.
     *
     * @param list<object>                                   $entities
     * @param array<string, list<object>>                   &$loaded the level guard shared with the include walk
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     */
    private function eagerLoad(
        Server $server,
        SerializerInterface $serializer,
        array $entities,
        string $type,
        JsonApiRequestInterface $request,
        array &$loaded,
        array &$linkages,
    ): void {
        if (!$serializer instanceof DeclaresEagerLoadsInterface) {
            return;
        }

        $tree = $this->eagerTree($serializer->eagerLoadRelationshipPaths());
        if ($tree !== []) {
            $this->eagerLoadLevel($server, $entities, $type, $request, $tree, $loaded, $linkages);
        }
    }

    /**
     * One eager level. Every segment is a declared to-one (core's warm-up validation
     * guarantees it), loaded like an included relation but never rendered as one.
     *
     * @param list<object>                                   $entities
     * @param array<string, mixed>                           $tree
     * @param array<string, list<object>>                   &$loaded
     * @param array<int, array<string, RelationshipLinkage>> $linkages
     */
    private function eagerLoadLevel(
        Server $server,
        array $entities,
        string $type,
        JsonApiRequestInterface $request,
        array $tree,
        array &$loaded,
        array &$linkages,
    ): void {
        if ($entities === []) {
            return;
        }

        foreach ($tree as $relationName => $children) {
            $relation = $this->types->relationNamedIncludingHidden($server, $type, $relationName);
            if ($relation === null) {
                // Core's warm-up validation rejects an unknown segment.
                continue;
            }

            $children = $this->subTree($children);
            $hasChildren = $children !== [];

            $targets = $loaded[$relationName]
                ?? $this->loadRelation($server, $type, $entities, $relation, $request, true, $hasChildren, $linkages);
            $loaded[$relationName] = $targets;

            if (!$hasChildren || $targets === []) {
                continue;
            }

            foreach ($this->groupByType($server, $relation, $targets) as $nextType => $group) {
                $nextLoaded = [];
                $this->eagerLoadLevel($server, $group, $nextType, $request, $children, $nextLoaded, $linkages);
            }
        }
    }

    /**
     * Whether `$relation` is part of the rendered include tree at this level: includable
     * for this caller, named (or defaulted) at `$basePath`, within the root's depth cap
     * and allowed paths. Includability is read off the level's first
     * entity; the transformer stays the per-object authority.
     *
     * @param array<string, int> $defaults
     * @param list<string>|null  $allowedPaths
     */
    private function isIncluded(
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        object $representative,
        string $basePath,
        string $childPath,
        array $defaults,
        ?int $maxDepth,
        ?array $allowedPaths,
    ): bool {
        if (!$relation->isIncludableFor($request, $representative)) {
            return false;
        }

        if (!$request->isIncludedRelationship($basePath, $relation->name(), $defaults)) {
            return false;
        }

        if ($maxDepth !== null && (\substr_count($childPath, '.') + 1) > $maxDepth) {
            return false;
        }

        return $allowedPaths === null || \in_array($childPath, $allowedPaths, true);
    }

    /**
     * Whether core renders `data` for `$relation` on `$entity` when it is not included.
     * Mirrors core's deferral: only a lazy relation with links to render, whose
     * load-state predicate reports it unloaded, renders links only.
     */
    private function rendersLinkageData(Server $server, object $entity, RelationInterface $relation): bool
    {
        return $this->router->rendersLinkageData($server, $entity, $relation);
    }

    /**
     * Whether `$relation`'s linkage alone is worth batching when it is unscoped: a
     * monomorphic to-many. A to-one renders its identifier without loading its target.
     */
    private function batchesLinkage(RelationInterface $relation): bool
    {
        return $relation->isToMany() && \count($relation->relatedTypes()) === 1;
    }

    /**
     * Whether the model already holds `$relation`'s value on `$entity`, as storage
     * reports it. With no load state wired every relation counts as loaded, so a store
     * whose models hold their relations in memory is never batched for linkage.
     */
    private function isLoadedOnModel(Server $server, object $entity, RelationInterface $relation): bool
    {
        return $this->router->isLoadedOnModel($server, $entity, $relation);
    }

    private function isScoped(RelationInterface $relation): bool
    {
        return $this->router->isScoped($relation);
    }

    /**
     * Reads the relation's current value off each entity (the lazy path), flattened to
     * the target objects.
     *
     * @param list<object> $entities
     *
     * @return list<object>
     */
    private function readTargets(array $entities, RelationInterface $relation, JsonApiRequestInterface $request): array
    {
        $targets = [];
        foreach ($entities as $entity) {
            $value = $relation->readValue($entity, $request);
            if (\is_object($value) && !\is_iterable($value)) {
                $targets[] = $value;

                continue;
            }

            if (\is_iterable($value)) {
                foreach ($value as $member) {
                    if (\is_object($member)) {
                        $targets[] = $member;
                    }
                }
            }
        }

        return $this->unique($targets);
    }

    /**
     * Groups targets by the JSON:API type they render as.
     *
     * @param list<object> $targets
     *
     * @return array<string, list<object>>
     */
    private function groupByType(Server $server, RelationInterface $relation, array $targets): array
    {
        $relatedTypes = $relation->relatedTypes();
        if (\count($relatedTypes) === 1) {
            return $targets === [] ? [] : [$relatedTypes[0] => $targets];
        }

        $groups = [];
        foreach ($targets as $target) {
            $type = $this->typeOf[\spl_object_id($target)] ?? null;
            if ($type !== null) {
                $groups[$type][] = $target;

                continue;
            }

            $serializer = $relation->resolveSerializer($target, $server);
            if ($serializer !== null) {
                $groups[$serializer->getType($target)][] = $target;
            }
        }

        return $groups;
    }

    private function refused(string $type, RelationInterface $relation, string $reason): \LogicException
    {
        return new \LogicException(\sprintf(
            'Relationship "%s" of type "%s" renders data, and its related type is scoped by its data provider, but %s. Rendering it from the model would bypass that scope. Give it an extractUsing() that applies the scope, make it lazy (no withData()) and do not include it, or hide it.',
            $relation->name(),
            $type,
            $reason,
        ));
    }

    /**
     * The criteria a relation loads its members with for a document: a to-many's whole
     * set in its default read order, a to-one's target with no criteria at all.
     */
    private function includeCriteria(Server $server, RelationInterface $relation, JsonApiRequestInterface $request): CollectionCriteria
    {
        if (!$relation->isToMany()) {
            return $this->plainIncludeCriteria($request);
        }

        return $this->relationCriteria->linkageFor($this->relatedResource($server, $relation), $relation, $request, $this->router->isPivot($relation), $server);
    }

    /**
     * Whether `$relation`'s members are read through the provider even where its scope
     * does not apply: a default read order or a filter default makes them differ from
     * the ones the model holds.
     */
    private function readsThroughProvider(Server $server, RelationInterface $relation): bool
    {
        $relatedResource = $this->relatedResource($server, $relation);

        return $this->relationCriteria->isOrdered($relatedResource, $relation)
            || $this->relationCriteria->hasFilterDefaults($relatedResource, $relation);
    }

    private function relatedResource(Server $server, RelationInterface $relation): ?AbstractResource
    {
        $relatedTypes = $relation->relatedTypes();

        return \count($relatedTypes) === 1 ? $this->types->resourceFor($server, $relatedTypes[0]) : null;
    }

    /**
     * Empty filters/sorts and no window: each parent's whole related set, scoped by the
     * provider.
     */
    private function plainIncludeCriteria(JsonApiRequestInterface $request): CollectionCriteria
    {
        return new CollectionCriteria(
            new QueryParameters(
                fields: [],
                includes: [],
                sort: [],
                filter: [],
                pagination: $request->getPagination(),
            ),
        );
    }

    /**
     * Folds dotted eager paths into a prefix tree, so `['author.country', 'author.city']`
     * becomes `['author' => ['country' => [], 'city' => []]]`.
     *
     * @param list<string> $paths
     *
     * @return array<string, mixed>
     */
    private function eagerTree(array $paths): array
    {
        /** @var array<string, mixed> $tree */
        $tree = [];
        foreach ($paths as $path) {
            $cursor = &$tree;
            foreach (\explode('.', $path) as $segment) {
                if ($segment === '') {
                    continue;
                }
                if (!\is_array($cursor[$segment] ?? null)) {
                    $cursor[$segment] = [];
                }
                $cursor = &$cursor[$segment];
            }
            unset($cursor);
        }

        return $tree;
    }

    /**
     * @return array<string, mixed>
     */
    private function subTree(mixed $node): array
    {
        $tree = [];
        if (\is_array($node)) {
            foreach ($node as $name => $children) {
                if (\is_string($name)) {
                    $tree[$name] = $children;
                }
            }
        }

        return $tree;
    }

    /**
     * @param CollectionResult<object> $result
     *
     * @return list<object>
     */
    private function itemsOf(CollectionResult $result): array
    {
        $items = \is_array($result->items)
            ? \array_values($result->items)
            : \iterator_to_array($result->items, false);

        return \array_values(\array_filter($items, static fn(mixed $item): bool => \is_object($item)));
    }

    /**
     * The root's include-depth cap (its own override, else the server default), with a
     * non-positive value meaning unlimited.
     */
    private function effectiveMaxDepth(SerializerInterface $serializer, Server $server): ?int
    {
        $depth = ($serializer instanceof IncludeControlsInterface ? $serializer->maxIncludeDepth() : null)
            ?? $server->maxIncludeDepth();

        return ($depth !== null && $depth <= 0) ? null : $depth;
    }

    /**
     * The smallest include-depth cap of the registered `$types`, each its own override
     * else the server default, or the server default when none is registered.
     *
     * @param list<string> $types
     */
    private function smallestMaxDepth(array $types, Server $server): ?int
    {
        $caps = [];
        foreach ($types as $type) {
            if ($server->hasSerializerFor($type)) {
                $caps[] = $this->effectiveMaxDepth($server->serializerFor($type), $server);
            }
        }
        if ($caps === []) {
            $depth = $server->maxIncludeDepth();

            return $depth !== null && $depth <= 0 ? null : $depth;
        }

        $capped = \array_filter($caps, static fn(?int $cap): bool => $cap !== null);

        return $capped === [] ? null : \min($capped);
    }

    private function serverName(JsonApiRequestInterface $request): string
    {
        $name = $request->getAttribute('_jsonapi_server');

        return \is_string($name) && $name !== '' ? $name : ServerProvider::DEFAULT_SERVER;
    }

    /**
     * @param iterable<object> $entities
     *
     * @return list<object>
     */
    private function materialize(iterable $entities): array
    {
        return \is_array($entities) ? \array_values($entities) : \iterator_to_array($entities, false);
    }

    /**
     * @param list<object> $objects
     */
    private function remember(array $objects): void
    {
        foreach ($objects as $object) {
            $this->known[\spl_object_id($object)] = true;
        }
    }

    /**
     * @param list<object> $objects
     *
     * @return list<object>
     */
    private function unique(array $objects): array
    {
        $unique = [];
        foreach ($objects as $object) {
            $unique[\spl_object_id($object)] = $object;
        }

        return \array_values($unique);
    }

    /**
     * Whether `fields[type]` renders the relation: it names it, or the relation is declared
     * `notSparseField()` and the fieldset isn't the empty one that renders no fields.
     */
    private static function rendersField(JsonApiRequestInterface $request, string $type, RelationInterface $relation): bool
    {
        return $request->isIncludedField($type, $relation->name())
            || (!$relation->isSparseField() && !\in_array('', $request->getIncludedFields($type), true));
    }
}
