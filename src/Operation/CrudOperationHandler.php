<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Operation;

use haddowg\JsonApi\Atomic\AtomicLoop;
use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\LinkRows\LinkRowWritePlan;
use haddowg\JsonApi\Exception\AdditionProhibited;
use haddowg\JsonApi\Exception\FullReplacementProhibited;
use haddowg\JsonApi\Exception\MemberMoveProhibited;
use haddowg\JsonApi\Exception\MembershipChangeProhibited;
use haddowg\JsonApi\Exception\RelationshipNotExists;
use haddowg\JsonApi\Exception\RelationshipTypeInappropriate;
use haddowg\JsonApi\Exception\RemovalProhibited;
use haddowg\JsonApi\Exception\RequestBodyInvalidJsonApi;
use haddowg\JsonApi\Exception\ResourceNotFound;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\OpenApi\Metadata\ActionResponses;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\Operation\AddToRelationshipOperation;
use haddowg\JsonApi\Operation\AtomicOperationsOperation;
use haddowg\JsonApi\Operation\CreateResourceOperation;
use haddowg\JsonApi\Operation\CustomActionOperation;
use haddowg\JsonApi\Operation\DeleteResourceOperation;
use haddowg\JsonApi\Operation\FetchRelatedOperation;
use haddowg\JsonApi\Operation\FetchRelationshipOperation;
use haddowg\JsonApi\Operation\FetchResourceOperation;
use haddowg\JsonApi\Operation\OperationContext;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Operation\RemoveFromRelationshipOperation;
use haddowg\JsonApi\Operation\UpdateRelationshipOperation;
use haddowg\JsonApi\Operation\UpdateResourceOperation;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PageInterface;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Request\RelatedQuery;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\DocumentMeta;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\GuardsMembershipInterface;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\PositionedRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Resource\Field\Time;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;
use haddowg\JsonApi\Resource\Filter\SupportsSingular;
use haddowg\JsonApi\Resource\MetaContext;
use haddowg\JsonApi\Resource\RequestMetaContext;
use haddowg\JsonApi\Resource\ResolvesCompletionRedirect;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Resource\Sort\RelationSorts;
use haddowg\JsonApi\Resource\WrittenMeta;
use haddowg\JsonApi\Response\AcceptedResponse;
use haddowg\JsonApi\Response\AtomicResultsResponse;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Response\ErrorResponse;
use haddowg\JsonApi\Response\IdentifierResponse;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApi\Response\NoContentResponse;
use haddowg\JsonApi\Response\RawResponse;
use haddowg\JsonApi\Response\RelatedResponse;
use haddowg\JsonApi\Response\SeeOtherResponse;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\RelationshipPagination;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Serializer\PolymorphicSerializer;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\Action\ActionInvoker;
use haddowg\JsonApiBundle\Atomic\AtomicLoopBackend;
use haddowg\JsonApiBundle\DataPersister\AcceptedForProcessing;
use haddowg\JsonApiBundle\DataPersister\AfterCommit;
use haddowg\JsonApiBundle\DataPersister\AsyncWriteNotAllowedInAtomicOperation;
use haddowg\JsonApiBundle\DataPersister\BeforeCommitValidation;
use haddowg\JsonApiBundle\DataPersister\BuildsPivotRowsInterface;
use haddowg\JsonApiBundle\DataPersister\DataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiBundle\DataPersister\DefersRelationshipWritesInterface;
use haddowg\JsonApiBundle\DataPersister\Doctrine\WrittenRelations;
use haddowg\JsonApiBundle\DataPersister\LinkRowPivots;
use haddowg\JsonApiBundle\DataPersister\MovedMember;
use haddowg\JsonApiBundle\DataPersister\PositionTargets;
use haddowg\JsonApiBundle\DataPersister\ReportsMovedMembersInterface;
use haddowg\JsonApiBundle\DataPersister\ReportsMovedToOneMemberInterface;
use haddowg\JsonApiBundle\DataPersister\StoresDateTimesInterface;
use haddowg\JsonApiBundle\DataPersister\StoresDecimalsInterface;
use haddowg\JsonApiBundle\DataPersister\WritesForeignKeysInterface;
use haddowg\JsonApiBundle\DataPersister\WritesLinkRowsInterface;
use haddowg\JsonApiBundle\DataPersister\WritesPolymorphicForeignKeysInterface;
use haddowg\JsonApiBundle\DataPersister\WritesPositionsInterface;
use haddowg\JsonApiBundle\DataPersister\WriteTransaction;
use haddowg\JsonApiBundle\DataPersister\WriteTransactionContext;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\CurrentMembers;
use haddowg\JsonApiBundle\DataProvider\DataProviderInterface;
use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\DataProvider\FetchesByIdsInterface;
use haddowg\JsonApiBundle\DataProvider\FilterPaths;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\DataProvider\PivotAwareProviderInterface;
use haddowg\JsonApiBundle\DataProvider\PivotCollectionResult;
use haddowg\JsonApiBundle\DataProvider\PivotCursorCollectionResult;
use haddowg\JsonApiBundle\DataProvider\PivotFields;
use haddowg\JsonApiBundle\DataProvider\Polymorphism;
use haddowg\JsonApiBundle\DataProvider\RelatedIncludeBatcher;
use haddowg\JsonApiBundle\DataProvider\RelatedReadRouter;
use haddowg\JsonApiBundle\DataProvider\RelationCountBatcher;
use haddowg\JsonApiBundle\DataProvider\RelationCriteriaFactory;
use haddowg\JsonApiBundle\DataProvider\RelationshipWindowBatcher;
use haddowg\JsonApiBundle\DataProvider\ScopedLinkageGuard;
use haddowg\JsonApiBundle\Event\AfterCreateEvent;
use haddowg\JsonApiBundle\Event\AfterDeleteEvent;
use haddowg\JsonApiBundle\Event\AfterFetchCollectionEvent;
use haddowg\JsonApiBundle\Event\AfterFetchOneEvent;
use haddowg\JsonApiBundle\Event\AfterRelationshipMutateEvent;
use haddowg\JsonApiBundle\Event\AfterSaveEvent;
use haddowg\JsonApiBundle\Event\AfterUpdateEvent;
use haddowg\JsonApiBundle\Event\BeforeApplyRelationshipEvent;
use haddowg\JsonApiBundle\Event\BeforeApplyUpdateEvent;
use haddowg\JsonApiBundle\Event\BeforeCreateEvent;
use haddowg\JsonApiBundle\Event\BeforeDeleteEvent;
use haddowg\JsonApiBundle\Event\BeforeEmbeddedRelationshipWriteEvent;
use haddowg\JsonApiBundle\Event\BeforeFetchCollectionEvent;
use haddowg\JsonApiBundle\Event\BeforeFetchRelatedEvent;
use haddowg\JsonApiBundle\Event\BeforeFetchRelationshipEvent;
use haddowg\JsonApiBundle\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiBundle\Event\BeforeRelationshipCommitEvent;
use haddowg\JsonApiBundle\Event\BeforeRelationshipMutateEvent;
use haddowg\JsonApiBundle\Event\BeforeSaveEvent;
use haddowg\JsonApiBundle\Event\BeforeUpdateEvent;
use haddowg\JsonApiBundle\Hook\DeletesEntityInterface;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\InstantiatesEntityInterface;
use haddowg\JsonApiBundle\Hook\InstantiatesPivotInterface;
use haddowg\JsonApiBundle\Hook\NamesParentsToValidateInterface;
use haddowg\JsonApiBundle\Serializer\BatchedRelationshipCount;
use haddowg\JsonApiBundle\Serializer\PivotLinkageParentSerializer;
use haddowg\JsonApiBundle\Serializer\PivotMapBatch;
use haddowg\JsonApiBundle\Serializer\PivotMetaSerializer;
use haddowg\JsonApiBundle\Serializer\PivotParentSerializer;
use haddowg\JsonApiBundle\Serializer\PivotRowSource;
use haddowg\JsonApiBundle\Serializer\PivotSubstitutingResolver;
use haddowg\JsonApiBundle\Serializer\RequestScopedOutputTimezone;
use haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipCount;
use haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipLinkage;
use haddowg\JsonApiBundle\Serializer\RequestScopedRelationshipPagination;
use haddowg\JsonApiBundle\Serializer\WindowedRelationshipLinkage;
use haddowg\JsonApiBundle\Serializer\WindowedRelationshipPagination;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;
use haddowg\JsonApiBundle\Server\RouteDescriptorRegistry;
use haddowg\JsonApiBundle\Server\ServerName;
use haddowg\JsonApiBundle\Server\ServerProvider;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;
use haddowg\JsonApiBundle\Validation\FilterValueValidator;
use haddowg\JsonApiBundle\Validation\ReadOnlyAttributeGuard;
use haddowg\JsonApiBundle\Validation\ReadOnlyRelationshipGuard;
use haddowg\JsonApiBundle\Validation\ResourceValidator;
use haddowg\JsonApiBundle\Validation\ValidationFailed;
use haddowg\JsonApiBundle\Validation\WireTypeValidator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The generic CRUD handler the {@see \haddowg\JsonApiBundle\Server\ServerFactory}
 * wires via `Server::withHandler()`, so `Server::dispatch($operation)` has a
 * target. It dispatches on the operation type to the per-type
 * {@see \haddowg\JsonApiBundle\DataProvider\DataProviderInterface} (reads) and
 * {@see \haddowg\JsonApiBundle\DataPersister\DataPersisterInterface} (writes)
 * resolved from their registries.
 *
 * Reads ({@see FetchResourceOperation}): a single fetch maps a missing resource
 * to a `404`; a collection fetch resolves the resource's declared `filters()`,
 * `allSorts()`, `pagination()` into a {@see CollectionCriteria}, asks the provider
 * to execute it, and renders a paginated {@see DataResponse::fromPage()} (else a
 * plain collection).
 *
 * Writes share one shape — resolve the persister, drive core's per-type hydrator
 * ({@see Server::hydratorFor()}), commit, render:
 *  - {@see CreateResourceOperation} hydrates a fresh {@see DataPersisterInterface::instantiate()}
 *    instance from the request body and persists it, rendering `201`, with a
 *    `Location` header when the type serves fetch-one;
 *  - {@see UpdateResourceOperation} loads the target through the read provider
 *    (a `404` when absent), hydrates the body onto it, and persists it (`200`);
 *  - {@see DeleteResourceOperation} loads the target (a `404` when absent),
 *    deletes it, and renders `204`.
 *
 * A `data.relationships` member on a create/update is **not** hydrated by core (a
 * scalar linkage id would land on a typed association property): the handler strips
 * it from the body so core hydrates only id + attributes, then sets each named
 * association through the persister's relationship seam
 * ({@see DataPersisterInterface::mutateRelationship()}, {@see Mode::Replace}) with
 * the commit deferred so the single {@see DataPersisterInterface::create()}/
 * {@see DataPersisterInterface::update()} flush owns it — a not-yet-persisted create
 * target is never flushed mid-association.
 *
 * Relationship reads share the same provider-resolution shape: load the parent
 * through the read provider (a `404` when absent), resolve the named relation on
 * the parent resource via core's {@see \haddowg\JsonApi\Resource\AbstractResource::relationNamed()}
 * (a JSON:API `404` {@see RelationshipNotExists} when the relationship is unknown
 * or its endpoint is suppressed — relationship routes stay parametric, so the
 * handler enforces each relation's endpoint-exposure flags), then
 * render —
 *  - {@see FetchRelatedOperation} renders the related domain value(s) through the
 *    *related* type's serializer: a single resource for a to-one (read off the
 *    parent via {@see RelationInterface::readValue()},
 *    {@see RelatedResponse::fromResource()}, `data:null` when empty), or — for a
 *    to-many — a queryable, paginated collection resolved over the related
 *    provider's {@see \haddowg\JsonApiBundle\DataProvider\DataProviderInterface::fetchRelatedCollection()}
 *    seam ({@see RelatedResponse::fromPage()}, else {@see RelatedResponse::fromCollection()});
 *  - {@see FetchRelationshipOperation} routes the parent through the *parent*
 *    type's serializer with the relationship name set, emitting linkage only
 *    ({@see IdentifierResponse::forRelationship()}).
 *
 * Relationship mutations ({@see UpdateRelationshipOperation} replace,
 * {@see AddToRelationshipOperation} add, {@see RemoveFromRelationshipOperation}
 * remove) share that parent-load + relation-resolve shape, then validate the
 * request shape against the relation (cardinality + the
 * {@see RelationInterface::allowsReplace()}/{@see RelationInterface::allowsRemove()}
 * mutability flags, throwing core's typed `400`/`403`s) and delegate the
 * storage-correct apply to the persister's relationship seam
 * ({@see DataPersisterInterface::mutateRelationship()}) — core owns the rules, the
 * persister owns the id → object/reference resolution and the association write — rendering the
 * resulting linkage (`200`).
 *
 * Core's typed exceptions (unknown filter/sort keys, hydration failures, the
 * validator bridge's `422`) propagate to the route-scoped `kernel.exception`
 * listener, which owns all error rendering on JSON:API routes.
 *
 * This is the generic, zero-per-type-handler CRUD engine: it drives every
 * registered type through the Provider/Persister SPIs and the per-type
 * serializer/hydrator, resolving each type's declarative metadata through the
 * {@see TypeMetadataResolver} seam so a type with no resource (a bare
 * serializer/hydrator pair) is tolerated without per-type branching — the
 * capstone. Per-type customization composes through the SPIs
 * (a higher-priority provider/persister), the serializer/hydrator overrides, or
 * decorating this handler; no per-type handler code is required.
 */
final class CrudOperationHandler implements \haddowg\JsonApi\Operation\OperationHandlerInterface
{
    /**
     * The profiles the related endpoint's windowing activated, surfaced on its response.
     *
     * @var list<\haddowg\JsonApi\Schema\Profile\ProfileInterface>
     */
    private array $relatedActivatedProfiles = [];

    /**
     * The primary resources this operation loaded relations for, by object id.
     *
     * @var array<int, true>
     */
    private array $preloaded = [];

    /**
     * The profiles the first pages the include walk cut activated, such as the cursor
     * pagination profile of a cursor-paginated include, surfaced on the response.
     *
     * @var array<string, \haddowg\JsonApi\Schema\Profile\ProfileInterface>
     */
    private array $includeProfiles = [];

    public function __construct(
        private readonly DataProviderRegistry $providers,
        private readonly DataPersisterRegistry $persisters,
        private readonly TypeMetadataResolver $types,
        private readonly RelationCriteriaFactory $relationCriteria,
        private readonly ?ResourceValidator $validator = null,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly ?FilterValueValidator $filterValues = null,
        private readonly ?RelationCountBatcher $countBatcher = null,
        private readonly ?RequestScopedRelationshipCount $relationshipCount = null,
        private readonly ?RelationshipWindowBatcher $windowBatcher = null,
        private readonly ?RequestScopedRelationshipPagination $relationshipPagination = null,
        private readonly ?RelatedIncludeBatcher $includeBatcher = null,
        private readonly ?ActionInvoker $actions = null,
        private readonly ?RequestScopedRelationshipLinkage $relationshipLinkage = null,
        private readonly ?WriteTransactionContext $txContext = null,
        private readonly ?\Symfony\Component\Routing\RouterInterface $router = null,
        // Optional PSR logger, handed to the AtomicLoopBackend so a deferred After*
        // hook that throws AFTER an atomic batch commits is logged (best-effort) rather
        // than failing the committed batch. Null on the single-op path (no batch).
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
        // The output timezone holder render paths outside a resource's attributes read
        // (pivot meta), set per operation from its Server.
        private readonly ?RequestScopedOutputTimezone $outputTimezone = null,
        // Applies the related endpoint's scope to written linkage.
        private readonly ?ScopedLinkageGuard $linkageGuard = null,
        // Each server's per-type operation allow-list, re-checked on writes that reach
        // the handler without a route the loader gated.
        private readonly ?RouteDescriptorRegistry $descriptors = null,
        // Reads a computed relation as the closure's value, narrowed to any scope.
        private readonly ?RelatedReadRouter $readRouter = null,
        // Resolves a type's id encoder from the class the operation's server serves it
        // with; bound per operation.
        private readonly ?IdEncoderResolver $idEncoders = null,
        // Runs the callbacks registered during a write once it commits.
        private readonly ?AfterCommit $afterCommit = null,
        // Resolves the caller's id for an atomic href addressing a singleton type.
        private readonly ?SingletonIdResolver $singletons = null,
        // The top-level meta each operation's document declares, whose extractUsing()
        // members are filled once the handler and its After hooks built the response.
        private readonly ?DocumentMetaResolver $documentMeta = null,
        // The declared request and resource object meta each write is validated against.
        private readonly ?RequestMetaResolver $requestMeta = null,
        // In debug mode each atomic result's declared meta is checked as it renders.
        private readonly bool $debug = false,
        // Checks each written value's JSON type when no validator is wired.
        private readonly WireTypeValidator $wireTypes = new WireTypeValidator(),
        // Collects the entities each write checks before it commits.
        private readonly ?BeforeCommitValidation $beforeCommit = null,
        // Notes each relation a fillUsing() hook wrote, so the response renders its linkage.
        private readonly ?WrittenRelations $writtenRelations = null,
    ) {}

    public function handle(\haddowg\JsonApi\Operation\JsonApiOperationInterface $operation): DataResponse|RelatedResponse|IdentifierResponse|MetaResponse|NoContentResponse|AcceptedResponse|SeeOtherResponse|AtomicResultsResponse|ErrorResponse|RawResponse
    {
        $server = $operation->context()->server;
        // Each operation installs its own linkage and pages; never render another's.
        $this->relationshipLinkage?->set(null);
        $this->relationshipLinkage?->setIncluded(null);
        $this->relationshipPagination?->set(null);
        $this->relationshipPagination?->setIncluded(null);
        // Nor another operation's counts.
        $this->relationshipCount?->set(null);
        $this->preloaded = [];
        $this->includeProfiles = [];
        $this->readRouter?->forgetPivotMaps();
        // A computed relation's closure runs again for each operation.
        $this->readRouter?->forgetComputedValues();
        // Related rows are judged against their own read gate afresh per operation.
        $serverName = $this->contextServerName($operation->context());
        $this->relationshipLinkage?->bind($server instanceof Server ? $server : null, $serverName);
        // Storage decodes ids with the encoder of the class this server serves.
        $this->idEncoders?->bind($serverName);
        $this->outputTimezone?->set($server instanceof \haddowg\JsonApi\Resource\ProvidesOutputTimezoneInterface ? $server->outputTimezone() : null);

        if ($operation instanceof CreateResourceOperation || $operation instanceof UpdateResourceOperation) {
            $this->assertObjectMembers($operation->body());
        }

        $response = match (true) {
            $operation instanceof FetchResourceOperation => $this->fetch($operation),
            $operation instanceof FetchRelatedOperation => $this->fetchRelated($operation),
            $operation instanceof FetchRelationshipOperation => $this->fetchRelationship($operation),
            $operation instanceof CreateResourceOperation => $this->create($operation),
            $operation instanceof UpdateResourceOperation => $this->update($operation),
            $operation instanceof DeleteResourceOperation => $this->delete($operation),
            $operation instanceof UpdateRelationshipOperation => RelationshipRefusals::atRelationship(fn() => $this->mutateRelationship($operation, $operation->body(), Mode::Replace)),
            $operation instanceof AddToRelationshipOperation => RelationshipRefusals::atRelationship(fn() => $this->mutateRelationship($operation, $operation->body(), Mode::Add)),
            $operation instanceof RemoveFromRelationshipOperation => RelationshipRefusals::atRelationship(fn() => $this->mutateRelationship($operation, $operation->body(), Mode::Remove)),
            $operation instanceof CustomActionOperation => $this->actions?->invoke($operation) ?? ErrorResponse::fromException(new ResourceNotFound()),
            $operation instanceof AtomicOperationsOperation => $this->atomic($operation),
            default => ErrorResponse::fromException(new ResourceNotFound()),
        };

        $request = $operation->context()->httpRequest();

        // A delete fills its meta-only document itself, with the resource it removed, and an
        // action below by the status its handler chose.
        if (($response instanceof DataResponse || $response instanceof RelatedResponse)
            && !$operation instanceof CustomActionOperation && !$operation instanceof DeleteResourceOperation
            && $this->documentMeta !== null && $server instanceof Server && $request instanceof JsonApiRequestInterface) {
            $response = $this->documentMeta->forOperation($server, $operation)->applyTo($response, $request);
        }

        // An action's 202 job document carries the members its Accepted response declares.
        if ($operation instanceof CustomActionOperation && $response instanceof AcceptedResponse && $request instanceof JsonApiRequestInterface) {
            $accepted = DocumentMeta::forActionStatus($operation->responds(), 202);
            if (!$accepted->isEmpty()) {
                $response = $response->withMeta($accepted->fill($response->meta(), $response->job(), $request));
            }
        }

        // An action's members are the ones its declared response carries for the status the
        // handler chose, else the one the server will render it with.
        if ($operation instanceof CustomActionOperation && ($response instanceof DataResponse || $response instanceof MetaResponse)
            && $request instanceof JsonApiRequestInterface) {
            $status = $response->explicitStatus()
                ?? ($response instanceof DataResponse ? ActionResponses::dataStatus($operation->responds()) : null)
                ?? 200;
            $response = DocumentMeta::forActionStatus($operation->responds(), $status)->applyTo($response, $request);
        }

        // An action builds its response before the include walk runs, so its resources,
        // and the job resource of its 202, load and render their pivots here.
        if (($response instanceof DataResponse || ($operation instanceof CustomActionOperation && $response instanceof AcceptedResponse))
            && $server instanceof Server && $request instanceof JsonApiRequestInterface) {
            $response = $this->loadRendered($server, $response, $request);
            if ($operation instanceof CustomActionOperation) {
                $response = $this->withRenderedPivotLinkage($server, $response, $request);
            }
        }

        return $this->withIncludeProfiles($response);
    }

    /**
     * Adds the profiles the include walk's first pages activated to a response that
     * renders them.
     *
     * @template TResponse of object
     *
     * @param TResponse $response
     *
     * @return TResponse
     */
    private function withIncludeProfiles(object $response): object
    {
        if ($this->includeProfiles === [] || (!$response instanceof DataResponse && !$response instanceof RelatedResponse && !$response instanceof AcceptedResponse)) {
            return $response;
        }

        $profiles = [];
        foreach ([...$response->activatedProfiles(), ...\array_values($this->includeProfiles)] as $profile) {
            $profiles[$profile->uri()] ??= $profile;
        }

        return $response->withActivatedProfiles(...\array_values($profiles));
    }

    /**
     * Loads the relations of the resources a response renders that this operation did
     * not load them for: a custom action's resources or the job resource of its `202`,
     * or ones an after-hook answered with. They render through the same windows, scoped
     * preload and counts a read runs, so no linkage, included resource or count is read
     * off the model.
     *
     * @template TResponse of DataResponse|AcceptedResponse
     *
     * @param TResponse $response
     *
     * @return TResponse
     */
    private function loadRendered(Server $server, DataResponse|AcceptedResponse $response, JsonApiRequestInterface $request): DataResponse|AcceptedResponse
    {
        $groups = $this->renderedGroups($response);
        $loaded = true;
        foreach ($groups as $members) {
            foreach ($members as $member) {
                $loaded = $loaded && isset($this->preloaded[\spl_object_id($member)]);
            }
        }
        if ($loaded || $groups === []) {
            return $response;
        }

        if (\count($groups) > 1) {
            $this->windowBatcher?->refuse($request);
            $this->relationshipPagination?->set(null);
            $this->relationshipLinkage?->set(null);
            $this->preloadGroups($groups, $request, $server);
            $this->applyGroupedRelationshipCounts($server, $groups, $request);

            return $response;
        }

        $type = \array_key_first($groups);
        $members = $groups[$type];
        $activatedProfiles = $this->applyRelationshipWindows($server, $type, $members, $request);
        $this->preloadIncludes($members, $type, $request, $server);
        $this->applyRelationshipCounts($server, $type, $members, $request);

        return $activatedProfiles === [] ? $response : $response->withActivatedProfiles(...$activatedProfiles);
    }

    /**
     * The resources `$response` renders as primary data, or as the job resource of a
     * `202`, grouped by the type each renders as.
     *
     * @return array<string, list<object>>
     */
    private function renderedGroups(DataResponse|AcceptedResponse $response): array
    {
        $serializer = $response->serializer();
        if ($serializer === null) {
            return [];
        }

        $groups = [];
        foreach ($response instanceof DataResponse ? $response->primaryResources() : [$response->job()] as $member) {
            if (\is_object($member)) {
                $groups[$serializer->getType($member)][] = $member;
            }
        }

        return $groups;
    }

    /**
     * Renders the pivot relations of the resources a custom action answered with as a
     * read renders them ({@see withPivotLinkage()}), on their linkage and on their
     * included members at every include path {@see loadRendered()} loaded. A response
     * of several types decorates each type's resources in turn.
     *
     * @template TResponse of DataResponse|AcceptedResponse
     *
     * @param TResponse $response
     *
     * @return TResponse
     */
    private function withRenderedPivotLinkage(Server $server, DataResponse|AcceptedResponse $response, JsonApiRequestInterface $request): DataResponse|AcceptedResponse
    {
        $serializer = $response->serializer();
        $groups = $this->renderedGroups($response);
        if ($serializer === null || $groups === []) {
            return $response;
        }

        $levels = $this->includeBatcher?->includedLevels() ?? [];
        $decorated = $serializer;
        foreach ($groups as $type => $members) {
            if ($server->hasSerializerFor($type)) {
                $decorated = $this->pivotLinkageAt($server, $type, $members, $decorated, $request, '', $levels, \count($groups) > 1 ? $type : null);
            }
        }

        return $decorated === $serializer ? $response : $response->withSerializer($decorated);
    }

    /**
     * `POST /operations` — the Atomic Operations batch (the headline executor, Slice
     * C). The single global handler grows this one arm so an
     * {@see AtomicOperationsOperation} dispatches through the SAME handler as every
     * CRUD operation: it builds a per-batch {@see AtomicLoopBackend} (which resolves
     * each sub-operation's target, applies it through THIS handler's own per-op CRUD
     * arms in-process, threads the shared local-id registry, and renders each result
     * fragment) and runs it through core's framework-agnostic {@see AtomicLoop} — which
     * owns the ordering, the all-or-nothing commit/rollback, and the failing-operation
     * pointer prefixing.
     *
     * **Decoration wraps the batch, not each sub-op.** A handler decorator sees this
     * one {@see AtomicOperationsOperation}; the sub-operations re-enter `$this`
     * directly (bypassing the decorator chain), so per-sub-op decoration is out of
     * scope — the batch is the unit of decoration.
     *
     * The {@see WriteTransactionContext} (always wired) is what makes the sub-operations'
     * After* lifecycle hooks defer to post-commit; the router (optional — present in the
     * bundle wiring) resolves an `href`-targeted operation. Absent the context the
     * batch cannot be run transactionally, so it is refused as unsupported.
     */
    private function atomic(AtomicOperationsOperation $operation): AtomicResultsResponse|ErrorResponse
    {
        $server = $this->server($operation->context());
        $request = $this->jsonApiRequest($operation->context());

        if ($this->txContext === null || $this->router === null) {
            return ErrorResponse::fromException(
                new \haddowg\JsonApiBundle\Atomic\AtomicOperationsUnavailable(),
            );
        }

        $backend = new AtomicLoopBackend(
            $operation->descriptors(),
            $server,
            $request,
            $this,
            $this->persisters,
            $this->txContext,
            $this->router,
            $this->types,
            $this->logger,
            $this->descriptors,
            $this->afterCommit,
            $this->singletons,
            $this->debug ? $this->documentMeta : null,
            $this->beforeCommit,
        );

        return (new AtomicLoop())->run($operation->descriptors(), $backend);
    }

    private function fetch(FetchResourceOperation $operation): DataResponse|SeeOtherResponse|ErrorResponse
    {
        $server = $this->server($operation->context());
        $type = $operation->target()->type;
        $provider = $this->providers->forType($type);
        $serializer = $server->serializerFor($type);

        $request = $operation->context()->httpRequest();
        $request = $request instanceof JsonApiRequestInterface ? $request : null;

        $id = $operation->target()->id;
        // A singleton fetch is never a collection: without the caller's id there is nothing to read.
        if ($id === null && $operation->target()->singleton) {
            return ErrorResponse::fromException(new ResourceNotFound());
        }
        if ($id !== null) {
            $model = $provider->fetchOne($type, $id);
            if ($model === null) {
                return ErrorResponse::fromException(new ResourceNotFound());
            }

            // Async-completion redirect: a serializer/resource that resolves a completion
            // location for the loaded entity answers a fetch-one with 303 See Other to the
            // produced resource — the read-side twin of the async-write AcceptedForProcessing
            // (declared in OpenAPI via a FetchOneResponse `new SeeOther()`; the hook drives runtime).
            if ($serializer instanceof ResolvesCompletionRedirect) {
                $location = $serializer->completionLocation($model);
                if ($location !== null) {
                    return SeeOtherResponse::to($location);
                }
            }

            // Under the Relationship Queries profile, window each rendered to-many
            // relation to page 1 of its profile-ordered/filtered set (the relatedQuery
            // sort/filter) and install the relationship-object pagination links seam. A no-op
            // when the profile is not negotiated.
            $activatedProfiles = $this->applyRelationshipWindows($server, $type, [$model], $request);

            // Load the relations the document renders through their providers (scoped
            // like the related endpoint, no N+1), descending into the windowed pages; a single
            // resource is a one-element list.
            $this->preloadIncludes([$model], $type, $request, $server);

            // Install the ?withCount batched counts for this single resource so its
            // relationship objects render meta.total.
            $this->applyRelationshipCounts($server, $type, [$model], $request);

            // Render each rendered-data pivot relation's linkage with its per-member
            // meta.pivot — the primary-document twin of the related/relationship
            // endpoints, where pivot already rides core's identifier-meta path. A no-op (the
            // plain serializer) for a type with no rendered-data
            // pivot relation, so there is zero overhead off the pivot path.
            $serializer = $this->withPivotLinkage($server, $type, [$model], $serializer, $request);

            $response = DataResponse::fromResource($model, $serializer);

            // The after-fetch-one hook (post-fetch) may replace the response — a
            // custom-action shaping of the read. Skipped for a programmatic dispatch
            // with no request to build the event from.
            if ($request !== null) {
                $event = new AfterFetchOneEvent($type, $request, $model, $this->serverName($request));
                $this->dispatch($event);
                $response = $event->response() ?? $response;
            }

            // Surface any profile a cursor-paginated included relation activated
            // (e.g. `?include=<cursorRelation>`), even when the primary resource
            // document itself carries no page profile.
            return $activatedProfiles === [] ? $response : $response->withActivatedProfiles(...$activatedProfiles);
        }

        // An all-or-nothing collection gate runs BEFORE the query: a subscriber (the
        // built-in `securityList` gate, or an app's own) may deny the whole
        // `GET /{type}` read (AccessDenied → 403) so a blocked caller never triggers a
        // collection query. Skipped for a programmatic dispatch with no request (no
        // security context to gate against). Row-level read authorization still belongs
        // in the query scope (a Doctrine extension hiding rows → 404).
        if ($request !== null) {
            $this->dispatch(new BeforeFetchCollectionEvent($type, $request, $this->serverName($request)));
        }

        // A bare serializer/hydrator pair declares no field inventory, so it has
        // no filter/sort vocabulary and no resource-level paginator.
        $resource = $this->types->resourceFor($server, $type);

        $filters = $resource?->allFilters() ?? [];
        $paths = FilterPaths::of($server, $resource, admission: $this->readRouter?->admissionFor($server), pivotRows: $this->readRouter?->pivotRows(), morphAdmission: $this->readRouter?->morphAdmissionFor($server), foreignKeyRead: $this->readRouter?->foreignKeyReaderFor($server), morphScopes: $this->readRouter !== null ? $this->readRouter->morphScopes(...) : null);

        // Validate each client-supplied filter value against the declared value
        // constraints before the filter reaches the provider, so a mistyped value
        // (filter[id]=banana on an integer column) is a clean 400 rather than the
        // provider's silent non-match (or, on a strict driver, a PDO 500). A no-op
        // without the optional validator, or for a filter with no declared
        // constraints; only the raw requested values are checked, never an
        // author-set default (docs/data-layer.md).
        $this->validateFilterValues($operation->queryParameters()->filter, $filters, $request, $paths);

        // A singular filter the client applied collapses the collection to a
        // zero-to-one response — a single resource (the first match) or null,
        // never an array, and never paginated (core docs/filters.md).
        $singular = $this->appliesSingularFilter($filters, $operation->queryParameters(), $request);

        // The resource's pagination() return is the single source of truth:
        // used verbatim, with `null` meaning *no pagination* (fetch-all). The base
        // impl returns the resolved server default, so a non-overriding resource still
        // inherits it; a bare serializer/hydrator pair (no resource) has no override
        // and falls back to the server default directly. A singular filter collapses
        // to a zero-to-one response, so it is never paginated.
        $paginator = $singular ? null : ($resource !== null ? $resource->pagination($server->defaultPaginator()) : $server->defaultPaginator());
        // Resolve a MultiPaginator to the concrete strategy this request selects, once
        // and up front, so every downstream `instanceof CursorPaginator` render/count
        // branch sees the child rather than the wrapper.
        if ($paginator !== null && $request !== null) {
            $paginator = $paginator->resolve($request);
        }
        $window = $paginator !== null && $request !== null ? $paginator->window($request) : null;

        // The single COUNT decision: a paginator counts when its own withCount()
        // author opt-in flipped it, OR the client asked `?withCount=_self_` (already
        // 400-ed by core's document gate if the resource is not countable(), so an
        // accepted `_self_` here implies countable). A cursor paginator has no author
        // opt-in, so only `_self_` counts a cursor page.
        $wantsCount = $paginator !== null
            && ($paginator->wantsCount() || ($request !== null && $request->countsRelationship('_self_')));

        $result = $provider->fetchCollection($type, new CollectionCriteria(
            $operation->queryParameters(),
            $filters,
            $resource?->allSorts() ?? [],
            $window,
            // Applied only when the request carries no `sort` (core docs/sorts.md); a
            // bare serializer/hydrator pair has no resource and so no default.
            $resource?->defaultSort() ?? [],
            wantsCount: $wantsCount,
            request: $request,
            paths: $paths,
        ));

        // Materialize once so the items can be both preloaded and rendered (and a
        // singular filter can peek the first without consuming a one-shot iterator).
        $items = \is_array($result->items) ? \array_values($result->items) : \iterator_to_array($result->items, false);

        if ($singular) {
            $first = $items[0] ?? null;

            // A singular filter collapses to a single resource; window + count it too.
            $activatedProfiles = $this->applyRelationshipWindows($server, $type, $first === null ? [] : [$first], $request);
            if ($first !== null) {
                $this->preloadIncludes([$first], $type, $request, $server);
            }
            $this->applyRelationshipCounts($server, $type, $first === null ? [] : [$first], $request);

            $singularSerializer = $this->withPivotLinkage($server, $type, $first === null ? [] : [$first], $serializer, $request);

            return $this->afterFetchCollection(
                DataResponse::fromResource($first, $singularSerializer),
                $type,
                $request,
                $items,
                null,
                $activatedProfiles,
            );
        }

        // Under the profile, window each parent's rendered to-many relations to page
        // 1 of their profile-ordered/filtered set — the per-parent windowed page 1 of
        // a collection include. A no-op when the profile is absent.
        // The returned profiles are the ones a cursor-paginated included relation
        // activated, surfaced onto the document below.
        $activatedProfiles = $this->applyRelationshipWindows($server, $type, $items, $request);

        // Load the relations the document renders across the whole page through their
        // providers (scoped like the related endpoint, no N+1), descending into the
        // windowed pages.
        $this->preloadIncludes($items, $type, $request, $server);

        // Install the ?withCount batched counts across the whole page in ONE grouped
        // count per relation (no N+1), so every parent's relationship objects render
        // meta.total.
        $this->applyRelationshipCounts($server, $type, $items, $request);

        // Render each rendered-data pivot relation's linkage with its per-member
        // meta.pivot across the whole page in ONE batched pivot-map read per relation
        // (no N+1) — the collection twin of the fetch-one wrap. A
        // no-op (the plain serializer) for a type with no rendered-data pivot relation.
        $serializer = $this->withPivotLinkage($server, $type, $items, $serializer, $request);

        // A cursor (keyset) page: the provider minted the boundary tokens (it owns
        // the row → boundary-value reader), so render through the paginator's cursor
        // path (CursorPaginator::fromBoundaries) carrying the pre-minted prev/next
        // tokens + the has-flags. `from`/`to` are the wire ids of the first/last
        // rendered rows (meta.page.from/to). A `?withCount=_self_` total renders as
        // the top-level meta.total only: a cursor page has no meta.page.total or last.
        if ($result instanceof CursorCollectionResult && $paginator instanceof CursorPaginator && $request !== null) {
            $from = $items === [] ? null : $serializer->getId($items[0]);
            $to = $items === [] ? null : $serializer->getId($items[\array_key_last($items)]);

            $response = DataResponse::fromPage(
                $paginator->fromBoundaries(
                    $request,
                    $items,
                    $result->cursorBefore ?? '',
                    $result->cursorAfter ?? '',
                    $result->hasMore,
                    $result->hasPrevious,
                    from: $from,
                    to: $to,
                ),
                $serializer,
            );
            if ($result->total !== null) {
                $response = $response->withMeta(['total' => $result->total]);
            }

            return $this->afterFetchCollection($response, $type, $request, $items, $paginator, $activatedProfiles);
        }

        // Fan the single resolved total to BOTH meta slots from one count, per this
        // matrix (never recount):
        //
        // - FETCH-ALL (no paginator): the whole collection is materialized, so its
        //   size is free — render `meta.total` UNCONDITIONALLY, no `meta.page`.
        // - PAGINATED + counted (`$result->total !== null`): the count-based page
        //   carries `meta.page.total`/`links.last`; the SAME int is echoed at
        //   top-level `meta.total` — never a second count.
        // - PAGINATED + count-free (`windowed`, total null): render a count-free page
        //   (self/first/prev/next, no total/last; `next` via `hasMore`) and NO
        //   `meta.total` — counting is opt-in (mirrors the related path).
        if ($paginator === null) {
            $response = DataResponse::fromCollection($items, $serializer)
                ->withMeta(['total' => \count($items)]);
        } elseif ($request !== null && $result->total !== null) {
            $response = DataResponse::fromPage($paginator->paginate($request, $items, $result->total), $serializer)
                ->withMeta(['total' => $result->total]);
        } elseif ($request !== null && $result->windowed) {
            $response = DataResponse::fromPage($paginator->paginateWithoutCount($request, $items, $result->hasMore), $serializer);
        } else {
            $response = DataResponse::fromCollection($items, $serializer);
        }

        return $this->afterFetchCollection($response, $type, $request, $items, $paginator, $activatedProfiles);
    }

    /**
     * Fires the after-fetch-collection hook (post-fetch), letting a subscriber/hook
     * replace the response. Skipped — the handler's response returned unchanged —
     * for a programmatic dispatch with no request to build the event from.
     *
     * @param list<object> $items the materialized collection
     */
    /**
     * @param list<object>                                          $items
     * @param PaginatorInterface|null                               $paginator         the request-resolved paginator that paged the collection, null when none ran
     * @param list<\haddowg\JsonApi\Schema\Profile\ProfileInterface> $activatedProfiles profiles a cursor-paginated included relation activated, surfaced onto the document's applied set
     */
    private function afterFetchCollection(DataResponse $response, string $type, ?JsonApiRequestInterface $request, array $items, ?PaginatorInterface $paginator, array $activatedProfiles = []): DataResponse
    {
        if ($request !== null) {
            $event = new AfterFetchCollectionEvent($type, $request, $items, $this->serverName($request), $paginator);
            $this->dispatch($event);
            $response = $event->response() ?? $response;
        }

        return $activatedProfiles === [] ? $response : $response->withActivatedProfiles(...$activatedProfiles);
    }

    /**
     * Whether the client applied a filter the resource declares
     * {@see SupportsSingular singular} — the trigger to collapse the collection to
     * a zero-to-one ({@see DataResponse::fromResource()}) response. A filter family's
     * key counts when the filter it resolves to is singular.
     *
     * @param list<FilterInterface> $filters
     */
    private function appliesSingularFilter(array $filters, QueryParameters $queryParameters, ?JsonApiRequestInterface $request): bool
    {
        foreach (\array_keys($queryParameters->filter) as $key) {
            $filter = FilterMatcher::match($filters, (string) $key, $request);
            if ($filter instanceof SupportsSingular && $filter->isSingular()) {
                return true;
            }
        }

        return false;
    }

    /**
     * `GET /{type}/{id}/{relationship}` — the related-resource(s) document. Loads
     * the parent, resolves the named relation, and renders through the related
     * type's serializer per cardinality:
     *  - a to-one reads the related object off the parent and resolves the
     *    serializer **from that object** ({@see RelationInterface::resolveSerializer()}),
     *    so a polymorphic to-one ({@see \haddowg\JsonApi\Resource\Field\MorphTo})
     *    renders the related object's own type; it renders a single resource
     *    (`data:null` for an empty to-one — `resolveSerializer(null, …)` falls back
     *    to the first registered serializer, valid for the null render);
     *  - a to-many resolves the *related* type's filter/sort/pagination vocabulary —
     *    merged with the relation's own scoped {@see RelationInterface::filters()}/
     *    {@see RelationInterface::sorts()} (extra filters/sorts available ONLY on this
     *    related endpoint, never the primary collection; the relation wins a key
     *    clash, core docs/relations.md) — into a {@see CollectionCriteria}, asks the related
     *    provider's
     *    {@see \haddowg\JsonApiBundle\DataProvider\DataProviderInterface::fetchRelatedCollection()}
     *    to execute it (scoped to the parent), and renders a paginated
     *    {@see RelatedResponse::fromPage()} (else a plain
     *    {@see RelatedResponse::fromCollection()}) — mirroring the primary
     *    collection path. Per-relation pagination resolves
     *    `relation paginator -> related resource paginator -> server default`. A
     *    polymorphic to-many ({@see \haddowg\JsonApi\Resource\Field\MorphToMany})
     *    has no single related type — so no shared filter/sort vocabulary and no
     *    related-resource paginator — and renders its mixed-type members through a
     *    {@see PolymorphicSerializer} that resolves each member's serializer from
     *    the member object.
     *
     * `?include` on the related resource flows through the same
     * {@see RelatedResponse} render path. A relation that suppresses its related
     * endpoint ({@see RelationInterface::exposesRelatedEndpoint()}) is enforced
     * here as a `404`, the route being parametric.
     */
    private function fetchRelated(FetchRelatedOperation $operation): RelatedResponse|ErrorResponse
    {
        $response = $this->fetchRelatedResponse($operation);
        $activated = $this->relatedActivatedProfiles;
        $this->relatedActivatedProfiles = [];

        return $response instanceof RelatedResponse && $activated !== []
            ? $response->withActivatedProfiles(...$activated)
            : $response;
    }

    /**
     * Windows the related items' own to-many relations under the Relationship Queries
     * profile, as a primary fetch does, so each related item's linkage, included members
     * and counts come from the same filtered, scoped set.
     *
     * @param list<object> $items
     */
    private function windowRelatedItems(Server $server, string $relatedType, array $items, JsonApiRequestInterface $request): void
    {
        $this->relatedActivatedProfiles = $this->applyRelationshipWindows($server, $relatedType, $items, $request);
    }

    private function fetchRelatedResponse(FetchRelatedOperation $operation): RelatedResponse|ErrorResponse
    {
        $server = $this->server($operation->context());
        $target = $operation->target();
        $type = $target->type;
        $relationshipName = (string) $target->relationship;

        $parent = $this->loadParent($type, $target->id);
        if ($parent === null) {
            return ErrorResponse::fromException(new ResourceNotFound());
        }

        // A relation hidden from this caller (its `hidden($when)` predicate needs the
        // parent) is a 404, as it is absent from the rendered resource. It runs before
        // the read gate so a 403 can't show that the relation exists.
        $server->refuseHiddenRelationRead($target, $parent, $this->jsonApiRequest($operation->context()));

        $relation = $this->resolveRelation($server, $type, $relationshipName);
        if ($relation === null) {
            return ErrorResponse::fromException(new RelationshipNotExists($relationshipName));
        }

        // A relation that suppresses its related endpoint (`withoutRelatedEndpoint()`)
        // is not reachable: the route stays parametric, so the handler enforces the
        // exposure flag as a `404` (reusing RelationshipNotExists) — ADR 0012.
        if (!$relation->exposesRelatedEndpoint()) {
            return ErrorResponse::fromException(new RelationshipNotExists($relationshipName));
        }

        // The related read reaches the parent through a single fetch, so by default it
        // carries the parent type's read-security gate exactly as the primary read does
        // (a read-gated resource is not reachable via its related endpoints, and the
        // served document — which reports this read secured iff FetchOne is — stays
        // faithful). A relation declaring its own `security(read:)` OVERRIDES that gate.
        $this->gateRelatedRead($type, $parent, $relation, $operation->context());
        $this->gateRelatedCollection($relation);
        $this->assertInMemoryRelatedObjects($type, [$parent], $this->jsonApiRequest($operation->context()), $server, [$relation]);

        // A polymorphic relation (MorphTo / MorphToMany, even over one type) has no
        // single related type to resolve a serializer or a shared filter/sort
        // vocabulary from up front: the serializer is resolved per related object
        // below.
        $relatedTypes = $relation->relatedTypes();
        $polymorphic = Polymorphism::of($relation);
        $relatedType = $relatedTypes[0] ?? $type;

        $request = $this->jsonApiRequest($operation->context());

        if ($relation->isToMany()) {
            // A polymorphic to-many's members span types, so it carries no single
            // related resource — no shared filter/sort vocabulary and no
            // related-resource paginator; only the relation's own paginator (or the
            // server default) applies, and members render through a
            // PolymorphicSerializer that resolves each member's serializer.
            $relatedResource = $polymorphic ? null : $this->types->resourceFor($server, $relatedType);
            $paginator = $this->relationCriteria->paginatorFor($relation, $relatedResource, $server);
            // Resolve a MultiPaginator to the concrete child before any cursor branch.
            $paginator = $paginator?->resolve($request);
            $window = $paginator?->window($request);

            // The related endpoint renders via CollectionDocument, which does NOT run
            // core's primary-collection `_self_` document gate — so the handler enforces
            // the relation's countable() here: `?withCount=_self_` on a non-countable
            // relation is a 400, mirroring the document gate's reject.
            if ($request->countsRelationship('_self_') && !$relation->isCountable()) {
                return ErrorResponse::fromException(
                    new \haddowg\JsonApi\Exception\RelationshipCountNotAllowed(['_self_']),
                );
            }

            // The single COUNT decision for the related collection: the relation's
            // paginator counts when its own withCount() author opt-in flipped it, OR the
            // client asked `?withCount=_self_` (gated above on the relation's countable()).
            $relWantsCount = $paginator !== null
                && ($paginator->wantsCount() || $request->countsRelationship('_self_'));

            $relatedProvider = $this->providers->forType($relatedType);

            // A pivot-backed belongsToMany over a pivot-aware provider (the Doctrine
            // reference) fetches the page AND the per-member pivot values in one
            // association-entity query, and renders each member's pivot values as
            // meta through a PivotMetaSerializer. The pivot field keys join the
            // recognised filter/sort vocabulary ONLY on this related endpoint, so
            // `?filter[position]`/`?sort=position` resolve (no 400) and route to the
            // pivot column; everywhere else (the primary collection, the in-memory
            // provider) a pivot key stays unrecognised (400).
            $pivot = $relatedProvider instanceof PivotAwareProviderInterface
                && $relatedProvider->supportsPivot($relatedType, $relation);
            // An inverse relation whose owners are scanned in memory carries its pivot values
            // with its page too, but takes no pivot filter or sort.
            $scanned = $this->readRouter?->scansInverse($relation) === true;

            // The related-collection endpoint resolves `?filter`/`?sort` against the
            // related resource's vocabulary *merged* with the relation's own scoped
            // filters()/sorts() — extra filters/sorts a relation declares for this ONE
            // relationship endpoint (core docs/relations.md), never reachable on the primary
            // /{relatedType} collection — plus, for a pivot relation, the pivot field
            // keys. The merge + criteria assembly + the 3-tier paginator chain are
            // owned by the RelationCriteriaFactory, shared verbatim with the
            // include/linkage windowing path. The merged vocabulary
            // rides the CollectionCriteria, so both providers' existing handlers apply
            // it unchanged, and the related resource's default order applies
            // to its sub-collection when the request sends no `sort` (a polymorphic
            // to-many has no single related resource, so no default).
            $criteria = $this->relationCriteria->criteriaFor(
                $operation->queryParameters(),
                $relatedResource,
                $relation,
                $window,
                includePivotFields: $pivot,
                wantsCount: $relWantsCount,
                request: $request,
                resources: $server,
                parentType: $type,
            );

            // The related endpoint validates a client-supplied filter value against
            // the declared constraints too — over the SAME merged vocabulary the
            // criteria carries (the related resource's filters, the relation's own
            // scoped filters, and any pivot filters), so a relation-scoped or
            // related-resource constrained filter rejects a mistyped value with the
            // same 400 (docs/data-layer.md).
            $this->validateFilterValues($operation->queryParameters()->filter, $criteria->filters, $criteria->request, $criteria->paths);

            if ($pivot || $scanned) {
                $pivotResult = $this->pivotPage($server, $type, $parent, $relation, $relatedType, $relatedProvider, $criteria, $request);

                $items = \is_array($pivotResult->items) ? \array_values($pivotResult->items) : \iterator_to_array($pivotResult->items, false);
                $this->windowRelatedItems($server, $relatedType, $items, $request);
                $this->preloadIncludes($items, $relatedType, $request, $server);
                $this->applyRelationshipCounts($server, $relatedType, $items, $request);
                $serializer = new PivotMetaSerializer(
                    $this->withPivotLinkage($server, $relatedType, $items, $server->serializerFor($relatedType), $request),
                    $pivotResult->pivotMap,
                    $relation,
                    $parent,
                    $this->outputTimezone?->timezone(),
                    source: $this->pivotSource($server, $type, $parent, $relatedProvider),
                    memberEncoder: $this->idEncoders?->encoderFor($relatedType),
                );

                // A cursor (keyset) pivot page: the provider minted the boundary
                // tokens off the same query that read the pivot map, so render
                // through the paginator's cursor path exactly as the non-pivot twin
                // below — the members ride the PivotMetaSerializer, so each carries
                // its `meta.pivot`. A `?withCount=_self_` total renders as the
                // top-level meta.total only.
                if ($pivotResult instanceof CursorCollectionResult && $paginator instanceof CursorPaginator) {
                    $from = $items === [] ? null : $serializer->getId($items[0]);
                    $to = $items === [] ? null : $serializer->getId($items[\array_key_last($items)]);

                    return $this->withCursorTotal(RelatedResponse::fromPage(
                        $paginator->fromBoundaries(
                            $request,
                            $items,
                            $pivotResult->cursorBefore ?? '',
                            $pivotResult->cursorAfter ?? '',
                            $pivotResult->hasMore,
                            $pivotResult->hasPrevious,
                            from: $from,
                            to: $to,
                        ),
                        $serializer,
                        $relation->isCountable(),
                    ), $pivotResult);
                }

                // Counted page: the single total fans to BOTH meta.page.total (inside
                // the count-based page) AND the universal top-level meta.total — one
                // count, two slots.
                if ($paginator !== null && $pivotResult->total !== null) {
                    return RelatedResponse::fromPage(
                        $paginator->paginate($request, $items, $pivotResult->total),
                        $serializer,
                        $relation->isCountable(),
                    )->withMeta(['total' => $pivotResult->total]);
                }

                // A non-countable pivot relation's windowed fetch carries no total,
                // only `hasMore` — render a count-free page (self/first/prev/next, no
                // total/last) so the pivot endpoint honours the universal countable()
                // gate exactly as the plain path does.
                if ($paginator !== null && $pivotResult->windowed) {
                    return RelatedResponse::fromPage(
                        $paginator->paginateWithoutCount($request, $items, $pivotResult->hasMore),
                        $serializer,
                        $relation->isCountable(),
                    );
                }

                // Fetch-all (no paginator): the whole related set is materialized, so
                // its size is free — render meta.total UNCONDITIONALLY.
                return RelatedResponse::fromCollection($items, $serializer, $relation->isCountable())
                    ->withMeta(['total' => \count($items)]);
            }

            // A MorphToMany declared with identifiedBy() pages its link rows, filtered and
            // sorted by their pivot fields and narrowed by each guarded type's provider,
            // and loads only the page's rows. Each row renders as its pair's type, which a
            // class serving several types can't report, with its link's meta.pivot.
            $identifiedTypes = null;
            $identifiedPivots = [];
            if ($this->readRouter !== null && RelatedReadRouter::identifiesMembers($relation)) {
                $this->validateFilterValues($operation->queryParameters()->filter, LinkRowQuery::filters($relation), $request);
                $identifiedTypes = [];
                $result = $this->readRouter->fetchIdentified($server, $type, $parent, $relation, $criteria, $request, $identifiedTypes, $identifiedPivots);
            } else {
                $result = match (true) {
                    $this->readRouter?->readsByForeignKey($relation) === true => $this->readRouter->foreignKeyPage($server, $type, $parent, $relation, $criteria, $request),
                    // The members render as resources, so what the closure returned loads first.
                    $this->readRouter?->isComputed($relation) === true => $this->readRouter->fetchComputed($server, $parent, $relation, $criteria, $request, load: true),
                    $this->readRouter?->readsOffModel($type, $relation) === true => $this->readRouter->fetchComputed($server, $parent, $relation, $criteria, $request, load: true),
                    // A to-many over several types reaching a scoped type serves its members
                    // narrowed per member type.
                    \count($relatedTypes) > 1 && $this->readRouter?->isScoped($relation) === true => $this->readRouter->fetchPolymorphic($server, $parent, $relation, $criteria, $request),
                    default => $relatedProvider->fetchRelatedCollection($relatedType, $parent, $relation, $criteria, $request),
                };
            }

            // Materialize once so the related members can be both preloaded and
            // rendered. A polymorphic page is preloaded per member type.
            $items = \is_array($result->items) ? \array_values($result->items) : \iterator_to_array($result->items, false);
            // The serializers a polymorphic page's members render through, keyed by type.
            $members = $server;
            if ($polymorphic) {
                // A polymorphic page spans types: each type counts its own members, and no
                // `relatedQuery` path names a relation of all of them.
                $this->windowBatcher?->refuse($request);
                $this->preloadPolymorphic($relation, $items, $request, $server, $identifiedTypes ?? []);
                $groups = $this->groupByRenderedType($relation, $items, $server, $identifiedTypes ?? []);
                $this->applyGroupedRelationshipCounts($server, $groups, $request);
                $members = $this->withGroupedPivotLinkage($server, $groups, $request);
            } else {
                $this->windowRelatedItems($server, $relatedType, $items, $request);
                $this->preloadIncludes($items, $relatedType, $request, $server);
                // ?withCount on a related collection counts the RELATED type's own
                // countable relations across the related page.
                $this->applyRelationshipCounts($server, $relatedType, $items, $request);
            }

            $serializer = match (true) {
                $identifiedTypes !== null => $this->identifiedSerializer($relation, $members, $identifiedTypes, $identifiedPivots),
                $polymorphic => PolymorphicSerializer::forRelation($relation, $members),
                default => $this->unqueriedPivot($server, $type, $this->withPivotLinkage($server, $relatedType, $items, $server->serializerFor($relatedType), $request), $relation, $parent, $relatedProvider, $relatedType),
            };

            // A cursor (keyset) related page: the provider minted the boundary tokens
            // (it owns the row → boundary-value reader), so render through the
            // paginator's cursor path (CursorPaginator::fromBoundaries) carrying the
            // pre-minted prev/next tokens + the has-flags — the related twin of the
            // primary collection's cursor branch. `from`/`to` are
            // the wire ids of the first/last rendered rows (meta.page.from/to). A
            // `?withCount=_self_` total renders as the top-level meta.total only.
            if ($result instanceof CursorCollectionResult && $paginator instanceof CursorPaginator) {
                $from = $items === [] ? null : $serializer->getId($items[0]);
                $to = $items === [] ? null : $serializer->getId($items[\array_key_last($items)]);

                return $this->withCursorTotal(RelatedResponse::fromPage(
                    $paginator->fromBoundaries(
                        $request,
                        $items,
                        $result->cursorBefore ?? '',
                        $result->cursorAfter ?? '',
                        $result->hasMore,
                        $result->hasPrevious,
                        from: $from,
                        to: $to,
                    ),
                    $serializer,
                    $relation->isCountable(),
                ), $result);
            }

            // Counted page: the single total fans to BOTH meta.page.total (inside the
            // count-based page) AND the universal top-level meta.total — one count, two
            // slots.
            if ($paginator !== null && $result->total !== null) {
                return RelatedResponse::fromPage(
                    $paginator->paginate($request, $items, $result->total),
                    $serializer,
                    $relation->isCountable(),
                )->withMeta(['total' => $result->total]);
            }

            // A count-free page: a non-countable relation's windowed fetch carries no
            // total, only `hasMore` — render a count-free page (self/first/prev/next,
            // no total/last) via the paginator's "do not count" mode.
            if ($paginator !== null && $result->windowed) {
                return RelatedResponse::fromPage(
                    $paginator->paginateWithoutCount($request, $items, $result->hasMore),
                    $serializer,
                    $relation->isCountable(),
                );
            }

            // Fetch-all (no paginator): the whole related set is materialized, so its
            // size is free — render meta.total UNCONDITIONALLY.
            return RelatedResponse::fromCollection($items, $serializer, $relation->isCountable())
                ->withMeta(['total' => \count($items)]);
        }

        // A to-one related endpoint has no collection, so `?withCount=_self_` is
        // invalid here — reject it up front (the to-one twin of the to-many `_self_`
        // gate above; RelatedResponse::fromResource also carries selfCountable:false so
        // core's document gate agrees).
        if ($request->countsRelationship('_self_')) {
            throw new \haddowg\JsonApi\Exception\RelationshipCountNotAllowed(['_self_']);
        }

        // Resolve the to-one serializer from the actual related object so a
        // polymorphic to-one (MorphTo) renders the object's own type. A null
        // related value has no object to discriminate, so resolveSerializer falls
        // back to the first registered serializer and the response renders
        // `data: null`.
        // The to-one is scoped exactly as its include is: a target the
        // related type's provider scope hides renders `data: null`.
        $related = $this->includeBatcher !== null
            ? $this->includeBatcher->scopeToOne($server, $type, $parent, $relation, $request)
            : $relation->readValue($parent, $request);

        // A polymorphic to-one (MorphTo) has no single related resource and so no shared
        // filter vocabulary — ANY requested filter key is unrecognised, exactly as the
        // polymorphic to-many path 400s through CriteriaApplier. There is no criteria to
        // run, so the offending key is surfaced directly as the same `400`
        // {@see \haddowg\JsonApi\Exception\FilterParamUnrecognized} (source.parameter
        // `filter[<key>]`). Gated on the requested filter being present (not on
        // `\is_object($related)`), so a filter on an empty polymorphic to-one still 400s.
        // It renders several types, so no `relatedQuery` path names a relation of it.
        if ($polymorphic) {
            $filter = $operation->queryParameters()->filter;
            if ($filter !== []) {
                throw new \haddowg\JsonApi\Exception\FilterParamUnrecognized(\array_key_first($filter));
            }
            $this->windowBatcher?->refuse($request);
        }

        // A relation filter that excludes the single related object nulls the to-one,
        // so it renders `data: null` and contributes nothing — the to-one twin of the
        // to-many endpoint's filtered collection. The filter is the operation's own
        // `?filter`, resolved against the SAME merged vocabulary the to-many endpoint
        // uses, validated the same (unknown key / mistyped value → the endpoint's 400).
        // A `relatedQuery` path names a relation of the related resource, never this one.
        // Monomorphic only: a polymorphic to-one has no single related resource and so no
        // shared filter vocabulary.
        if (\is_object($related) && !$polymorphic) {
            $filter = $operation->queryParameters()->filter;
            if ($filter !== []) {
                $relatedResource = $this->types->resourceFor($server, $relatedType);
                $criteria = $this->relationCriteria->criteriaFor(
                    new QueryParameters(fields: [], includes: [], sort: [], filter: $filter, pagination: $request->getPagination()),
                    $relatedResource,
                    $relation,
                    null,
                    includePivotFields: false,
                    request: $request,
                    resources: $server,
                    parentType: $type,
                );
                $this->validateFilterValues($filter, $criteria->filters, $criteria->request, $criteria->paths);

                if (!$this->providers->forType($relatedType)->relatedToOneMatches($relatedType, $related, $relation, $criteria, $request)) {
                    $related = null;
                }
            }
        }

        // An identified MorphTo's target renders as its stored pair's type, which its
        // candidates' getType() need not tell apart.
        $storedType = \is_object($related) && $relation instanceof MorphTo && $relation->storesIdentifiers()
            ? $relation->storedIdentifier($parent, $request)[0] ?? null
            : null;
        if ($storedType !== null && !$server->hasSerializerFor($storedType)) {
            $storedType = null;
        }

        // A target the caller may not read through its own type reads as absent.
        if ($this->relationshipLinkage !== null) {
            $related = $this->relationshipLinkage->readableTarget($related, $relation, $storedType);
        }

        $serializer = $storedType !== null && \is_object($related)
            ? $server->serializerFor($storedType)
            : $relation->resolveSerializer($related, $server) ?? $server->serializerFor($relatedType);

        // Load the related resource's own rendered relations (a single related object
        // as a one-element list) so its includes and linkage are scoped and do not
        // N+1. Grouped by the object's own type, so a polymorphic
        // to-one is covered too. An absent target still checks the `relatedQuery` paths.
        if (!$polymorphic) {
            $this->windowRelatedItems($server, $relatedType, \is_object($related) ? [$related] : [], $request);
        }
        if (\is_object($related)) {
            $this->preloadPolymorphic($relation, [$related], $request, $server, $storedType !== null ? [\spl_object_id($related) => $storedType] : []);
        }

        // ?withCount counts the related resource's own countable relations, keyed by
        // the object's own type so a MorphTo target counts as itself.
        $this->applyRelationshipCounts(
            $server,
            \is_object($related) ? $storedType ?? $serializer->getType($related) : $relatedType,
            \is_object($related) ? [$related] : [],
            $request,
        );

        if (\is_object($related)) {
            $serializer = $this->withPivotLinkage($server, $storedType ?? $serializer->getType($related), [$related], $serializer, $request);
        }

        // A target of a relation over several types renders as a member of their union,
        // like a polymorphic to-many's page, so the include paths it takes follow the
        // relation, as the up-front include check reads them, not the one type it has.
        if (\is_object($related) && \count($relation->relatedTypes()) > 1) {
            $resolved = $serializer;
            $serializer = new PolymorphicSerializer(
                static fn(): SerializerInterface => $resolved,
                PolymorphicSerializer::forRelation($relation, $server)->members(),
            );
        }

        return RelatedResponse::fromResource($related, $serializer);
    }

    /**
     * Validates each client-supplied `filter[<key>]` value against the value
     * constraints the matching declared filter carries, through the optional
     * {@see FilterValueValidator} (wired only when `symfony/validator` is present),
     * before the filters reach the provider. A no-op without the validator, or when
     * no requested filter declares constraints; on a violation it throws core's
     * {@see \haddowg\JsonApi\Exception\FilterValueInvalid} (`400`, `source.parameter`
     * on `filter[<key>]`), which propagates to the route-scoped exception listener.
     * Only the **raw** requested values are validated, never an author-set
     * `default()` — the default folding happens later in the provider's
     * {@see \haddowg\JsonApiBundle\DataProvider\CriteriaApplier} (docs/data-layer.md).
     *
     * The `$requested` map is the raw requested `filter[<key>]` to validate. On a
     * to-one related/relationship endpoint this is the MERGED map (the operation's
     * own `?filter` ⊕ the relatedQuery `[filter]`, the same map driven into the
     * criteria), so a mistyped relatedQuery filter value is rejected the same as a
     * mistyped `?filter` value. All values are raw
     * client input, so an author default is still never validated.
     *
     * @param array<string, mixed>  $requested the raw requested `filter[<key>]` map
     * @param list<FilterInterface> $filters
     * @param ?FilterPaths          $paths     resolves a traversal filter's path, so a relationship leaf validates against the related id's format
     */
    private function validateFilterValues(array $requested, array $filters, ?JsonApiRequestInterface $request, ?FilterPaths $paths = null): void
    {
        $this->filterValues?->validate($requested, $filters, $request, $paths);
    }

    /**
     * A {@see PolymorphicSerializer} for the related page of a `MorphToMany` declared
     * with `identifiedBy()`: each row renders with the serializer of the type its pair
     * named, carrying its link's `meta.pivot` when it has one. Every related type is a
     * member type, so `?withCount` counts what any of them counts.
     *
     * @param array<int, string>               $types  each row's type, keyed by object id
     * @param array<int, array<string, mixed>> $pivots each row's `meta.pivot`, keyed by object id
     */
    private function identifiedSerializer(RelationInterface $relation, SerializerResolverInterface $resolver, array $types, array $pivots = []): PolymorphicSerializer
    {
        return new PolymorphicSerializer(
            static function (mixed $object) use ($relation, $resolver, $types, $pivots): SerializerInterface {
                if (!\is_object($object) || !isset($types[\spl_object_id($object)])) {
                    throw new \LogicException(\sprintf('No stored pair of the "%s" relationship names a related object.', $relation->name()));
                }

                $serializer = $resolver->serializerFor($types[\spl_object_id($object)]);
                // A relation with pivot fields gives each member its `meta.pivot`, empty
                // when every field is hidden for the request.
                return $relation instanceof PivotRelationInterface && $relation->pivotFields() !== []
                    ? new PivotMetaSerializer($serializer, [$serializer->getId($object) => $pivots[\spl_object_id($object)] ?? []])
                    : $serializer;
            },
            PolymorphicSerializer::forRelation($relation, $resolver)->members(),
        );
    }


    /**
     * `GET /{type}/{id}/relationships/{relationship}` — the relationship-linkage
     * document (resource identifiers only). Loads the parent, validates the
     * relationship exists, and routes the parent through the *parent* type's
     * serializer with the relationship name set so the transformer emits linkage.
     *
     * A relation that suppresses its relationship endpoint
     * ({@see RelationInterface::exposesRelationshipEndpoint()}) is enforced here as
     * a `404`, the route being parametric.
     */
    private function fetchRelationship(FetchRelationshipOperation $operation): IdentifierResponse|ErrorResponse
    {
        $server = $this->server($operation->context());
        $target = $operation->target();
        $type = $target->type;
        $relationshipName = (string) $target->relationship;

        $parent = $this->loadParent($type, $target->id);
        if ($parent === null) {
            return ErrorResponse::fromException(new ResourceNotFound());
        }

        $server->refuseHiddenRelationRead($target, $parent, $this->jsonApiRequest($operation->context()));

        $relation = $this->resolveRelation($server, $type, $relationshipName);
        if ($relation === null) {
            return ErrorResponse::fromException(new RelationshipNotExists($relationshipName));
        }

        // A relation that suppresses its relationship endpoint
        // (`withoutRelationshipEndpoint()`) is enforced handler-side as a `404`
        // because the route is parametric.
        if (!$relation->exposesRelationshipEndpoint()) {
            return ErrorResponse::fromException(new RelationshipNotExists($relationshipName));
        }

        // The relationship read reaches the parent through a single fetch, so by default
        // it carries the parent type's read-security gate exactly as the primary read
        // does (a read-gated resource is not reachable via its relationship endpoints,
        // and the served document — which reports this read secured iff FetchOne is —
        // stays faithful). A relation declaring its own `security(read:)` OVERRIDES it.
        $this->gateRelationshipRead($type, $parent, $relation, $operation->context());
        $this->gateRelatedCollection($relation);
        $this->assertInMemoryRelatedObjects($type, [$parent], $this->jsonApiRequest($operation->context()), $server, [$relation]);

        // The relationship-linkage/pagination seams are request-scoped singletons
        // (reset between messages). Clear any backing a prior render left so this
        // endpoint reads only what the to-many windowing below installs — nothing for a
        // to-one, pivot, polymorphic, or whole-association render.
        $this->relationshipLinkage?->set(null);
        $this->relationshipPagination?->set(null);

        // A to-one and a polymorphic relationship render off the parent: apply the related
        // type's scope first, exactly as an include does. A monomorphic
        // to-many is fetched through its provider below.
        // An identified MorphToMany is paged below instead.
        if ((!$relation->isToMany() || Polymorphism::of($relation)) && !RelatedReadRouter::identifiesMembers($relation)) {
            $this->relationshipLinkage?->setIncluded(
                $this->includeBatcher?->scopeRelationship($server, $type, $parent, $relation, $this->jsonApiRequest($operation->context())),
            );
        }

        // A relation filter that excludes a to-one's single related object nulls the
        // linkage: resolve the merged filter vocabulary, match the one related object,
        // and on a no-match write `null` onto the parent's to-one property BEFORE the
        // serializer reads linkage off it — so core emits null linkage.
        // A GET read, so nothing flushes. Monomorphic only (a polymorphic to-one carries
        // no shared filter vocabulary). The filter is the endpoint's own `?filter`: the
        // linkage is the primary data here, which `relatedQuery` does not address.
        if (!$relation->isToMany() && Polymorphism::isMonomorphic($relation)) {
            $request = $this->jsonApiRequest($operation->context());
            $filter = $operation->queryParameters()->filter;
            if ($filter !== []) {
                $relatedType = $relation->relatedTypes()[0];
                // A related provider that batches the to-one is the source of its target.
                $targets = $this->readRouter?->relatedToOneTargets($server, $type, [$parent], $relation, $request);
                $related = $targets !== null
                    ? ($targets[$server->serializerFor($type)->getId($parent)] ?? null)
                    : $relation->readValue($parent, $request);
                if (\is_object($related)) {
                    $relatedResource = $this->types->resourceFor($server, $relatedType);
                    $criteria = $this->relationCriteria->criteriaFor(
                        new QueryParameters(fields: [], includes: [], sort: [], filter: $filter, pagination: $request->getPagination()),
                        $relatedResource,
                        $relation,
                        null,
                        includePivotFields: false,
                        request: $request,
                        resources: $server,
                        parentType: $type,
                    );
                    $this->validateFilterValues($filter, $criteria->filters, $criteria->request, $criteria->paths);

                    if (!$this->providers->forType($relatedType)->relatedToOneMatches($relatedType, $related, $relation, $criteria, $request)) {
                        $this->relationshipLinkage?->set(new WindowedRelationshipLinkage([], [
                            \spl_object_id($parent) => [$relation->name() => ToOneRelationshipLinkage::none()],
                        ]));
                    }
                }
            }
        } elseif (!$relation->isToMany() && Polymorphism::of($relation)) {
            // A polymorphic to-one (MorphTo) carries no shared filter vocabulary, so ANY
            // requested filter key is unrecognised — the same `400` the polymorphic
            // to-many surfaces. Gated on the requested filter being present (not on
            // a target existing), so a filter on an empty polymorphic to-one still 400s.
            $filter = $operation->queryParameters()->filter;
            if ($filter !== []) {
                throw new \haddowg\JsonApi\Exception\FilterParamUnrecognized(\array_key_first($filter));
            }
        }

        $relatedType = $relation->relatedTypes()[0] ?? $type;
        $relatedProvider = $this->providers->supportsType($relatedType) ? $this->providers->forType($relatedType) : null;

        // A pivot-backed belongsToMany relationship (linkage) endpoint is a real
        // queryable, paginated collection at parity with its related-resource twin, AND
        // renders each member's pivot values as identifier `meta.pivot`. It windows the
        // pivot collection (`fetchRelatedPivotCollection`, the windowed twin of the
        // whole-association map), supplies the page-1 linkage + pagination out-of-band
        // through the relationship seams, and renders through a PivotParentSerializer that
        // rebinds this one relationship's linkage to a PivotMetaSerializer over the
        // WINDOWED pivot map — the two compose because PivotSubstitutingResolver delegates
        // the linkage/pagination seams to the Server.
        // An inverse relation whose owners are scanned in memory renders the same way, with no
        // pivot filter or sort.
        $scanned = $relatedProvider !== null && $this->readRouter?->scansInverse($relation) === true;
        if ($relatedProvider !== null && ($scanned || ($relatedProvider instanceof PivotAwareProviderInterface && $relatedProvider->supportsPivot($relatedType, $relation)))) {
            $request = $this->jsonApiRequest($operation->context());
            $relatedResource = $this->types->resourceFor($server, $relatedType);
            $paginator = $this->relationCriteria->paginatorFor($relation, $relatedResource, $server);
            // Resolve a MultiPaginator to the concrete child before any cursor branch.
            $paginator = $paginator?->resolve($request);
            $window = $paginator?->window($request);

            if ($request->countsRelationship('_self_') && !$relation->isCountable()) {
                return ErrorResponse::fromException(
                    new \haddowg\JsonApi\Exception\RelationshipCountNotAllowed(['_self_']),
                );
            }

            $relWantsCount = $paginator !== null
                && ($paginator->wantsCount() || $request->countsRelationship('_self_'));

            // includePivotFields: true joins the pivot field keys into the recognised
            // filter/sort vocabulary, so `?filter[<pivotField>]`/`?sort=<pivotField>`
            // resolve to the pivot column on this endpoint (as on the related endpoint).
            $criteria = $this->relationCriteria->criteriaFor(
                $operation->queryParameters(),
                $relatedResource,
                $relation,
                $window,
                includePivotFields: !$scanned,
                wantsCount: $relWantsCount,
                request: $request,
                resources: $server,
                parentType: $type,
            );
            $this->validateFilterValues($operation->queryParameters()->filter, $criteria->filters, $criteria->request, $criteria->paths);

            $pivotResult = $this->pivotPage($server, $type, $parent, $relation, $relatedType, $relatedProvider, $criteria, $request);
            $items = \is_array($pivotResult->items) ? \array_values($pivotResult->items) : \iterator_to_array($pivotResult->items, false);

            // Linkage-only response (IdentifierResponse) — a relationship endpoint carries no
            // compound `included`; the pivot meta rides the windowed
            // map below, so there is nothing to preload here.
            $page = $this->supplyWindowedRelationship($parent, $relationshipName, $items, $paginator, $pivotResult, $relWantsCount, $request, $operation->queryParameters());

            // The pivot meta rides the WINDOWED page's map: a PivotMetaSerializer over the
            // page-1 pivot map, bound to this relationship by the PivotParentSerializer.
            $pivotSerializer = new PivotMetaSerializer($server->serializerFor($relatedType), $pivotResult->pivotMap, $relation, $parent, $this->outputTimezone?->timezone(), source: $this->pivotSource($server, $type, $parent, $relatedProvider), memberEncoder: $this->idEncoders?->encoderFor($relatedType));
            $parentSerializer = new PivotParentSerializer(
                $server->serializerFor($type),
                $relationshipName,
                $relation,
                $server,
                $pivotSerializer,
            );

            // The wrapper hides the relation from core's `_self_` gate, so it is
            // handed the relation's countable() directly.
            $response = IdentifierResponse::forRelationship($parent, $parentSerializer, $relationshipName, $relation->isCountable());

            return $this->linkageResponse($response, $page, $pivotResult, $request);
        }

        // A MorphToMany declared with identifiedBy() pages its admitted link rows exactly as
        // its related endpoint does, filtered and sorted by their pivot fields, and renders
        // them without loading a member; core renders each meta.pivot off its row.
        if ($this->readRouter !== null && RelatedReadRouter::identifiesMembers($relation)) {
            $request = $this->jsonApiRequest($operation->context());
            $this->validateFilterValues($operation->queryParameters()->filter, LinkRowQuery::filters($relation), $request);
            $paginator = $this->relationCriteria->paginatorFor($relation, null, $server)?->resolve($request);

            if ($request->countsRelationship('_self_') && !$relation->isCountable()) {
                return ErrorResponse::fromException(
                    new \haddowg\JsonApi\Exception\RelationshipCountNotAllowed(['_self_']),
                );
            }

            $relWantsCount = $paginator !== null
                && ($paginator->wantsCount() || $request->countsRelationship('_self_'));
            $criteria = $this->relationCriteria->criteriaFor(
                $operation->queryParameters(),
                null,
                $relation,
                $paginator?->window($request),
                includePivotFields: false,
                wantsCount: $relWantsCount,
                request: $request,
                resources: $server,
                parentType: $type,
            );

            $result = $this->readRouter->pageIdentified($server, $type, $parent, $relation, $criteria, $request);
            $items = \is_array($result->items) ? \array_values($result->items) : \iterator_to_array($result->items, false);
            $page = $this->supplyWindowedRelationship($parent, $relationshipName, $items, $paginator, $result, $relWantsCount, $request, $operation->queryParameters());

            $response = IdentifierResponse::forRelationship($parent, $server->serializerFor($type), $relationshipName);

            return $this->linkageResponse($response, $page, $result, $request);
        }

        // A polymorphic to-many (MorphToMany) relationship endpoint's members span types,
        // so there is no single related provider or shared filter/sort vocabulary and no
        // single serializer to render a windowed linkage through — querying it is a
        // fast-follow. Rather than silently ignore a requested `?filter`/`?sort`/`?page`,
        // reject it with the related endpoint's same `400` (the projector advertises no
        // query parameters for a polymorphic relationship endpoint); with
        // none requested it renders the whole association below.
        if ($relation->isToMany() && Polymorphism::of($relation)) {
            $queryParameters = $operation->queryParameters();
            if ($queryParameters->filter !== []) {
                throw new \haddowg\JsonApi\Exception\FilterParamUnrecognized(\array_key_first($queryParameters->filter));
            }
            if ($queryParameters->sort !== []) {
                throw new \haddowg\JsonApi\Exception\SortingUnsupported();
            }
            if ($queryParameters->pagination !== []) {
                throw new \haddowg\JsonApi\Exception\QueryParamUnrecognized('page');
            }
        }

        // A monomorphic, non-pivot to-many relationship (linkage) endpoint is a real
        // queryable, paginated collection at parity with its related-resource twin
        // (`GET /{type}/{id}/{rel}`): `?filter`/`?sort` scope against the same merged
        // vocabulary, and pagination is on by default (the relation's paginator). It
        // mirrors fetchRelated()'s to-many fetch, then supplies the page-1 linkage and
        // its pagination OUT-OF-BAND through the relationship-linkage/pagination seams —
        // NOT a destructive write onto the parent property (which would corrupt a sibling
        // relation sharing the backing column).
        if ($relation->isToMany() && Polymorphism::isMonomorphic($relation) && $relatedProvider !== null) {
            $request = $this->jsonApiRequest($operation->context());
            $relatedResource = $this->types->resourceFor($server, $relatedType);
            $paginator = $this->relationCriteria->paginatorFor($relation, $relatedResource, $server);
            // Resolve a MultiPaginator to the concrete child before any cursor branch.
            $paginator = $paginator?->resolve($request);
            $window = $paginator?->window($request);

            // The linkage collection honours the same `?withCount=_self_` gate as the
            // related endpoint: `_self_` names THIS relationship's collection, so it is a
            // 400 on a non-countable relation (the to-many twin of fetchRelated's gate).
            if ($request->countsRelationship('_self_') && !$relation->isCountable()) {
                return ErrorResponse::fromException(
                    new \haddowg\JsonApi\Exception\RelationshipCountNotAllowed(['_self_']),
                );
            }

            // The single COUNT decision, mirroring fetchRelated: the paginator
            // counts when its own withCount() opt-in flipped it OR the client asked
            // `?withCount=_self_` (gated above).
            $relWantsCount = $paginator !== null
                && ($paginator->wantsCount() || $request->countsRelationship('_self_'));

            // The merged filter/sort vocabulary (related resource ⊕ relation-scoped) and
            // the 3-tier paginator chain are owned by the shared RelationCriteriaFactory —
            // identical to the related endpoint, so an unknown key is the same 400.
            $criteria = $this->relationCriteria->criteriaFor(
                $operation->queryParameters(),
                $relatedResource,
                $relation,
                $window,
                includePivotFields: false,
                wantsCount: $relWantsCount,
                request: $request,
                resources: $server,
                parentType: $type,
            );
            $this->validateFilterValues($operation->queryParameters()->filter, $criteria->filters, $criteria->request, $criteria->paths);

            $result = match (true) {
                $this->readRouter?->readsByForeignKey($relation) === true => $this->readRouter->foreignKeyPage($server, $type, $parent, $relation, $criteria, $request),
                $this->readRouter?->isComputed($relation) === true => $this->readRouter->fetchComputed($server, $parent, $relation, $criteria, $request, load: $this->readRouter->readsComputedTargets($server, $relation, false)),
                $this->readRouter?->readsOffModel($type, $relation) === true => $this->readRouter->fetchComputed($server, $parent, $relation, $criteria, $request),
                default => $relatedProvider->fetchRelatedCollection($relatedType, $parent, $relation, $criteria, $request),
            };
            $items = \is_array($result->items) ? \array_values($result->items) : \iterator_to_array($result->items, false);

            // A relationship endpoint renders linkage only — an IdentifierResponse never
            // carries a compound `included`, so `?include` here is
            // inert and there is nothing to preload (the old preload was mis-rooted and
            // rendered nothing — a wasted fetch).
            $page = $this->supplyWindowedRelationship($parent, $relationshipName, $items, $paginator, $result, $relWantsCount, $request, $operation->queryParameters());

            $pivotSerializer = $this->unqueriedPivot($server, $type, $server->serializerFor($relatedType), $relation, $parent, $relatedProvider, $relatedType);
            $parentSerializer = $pivotSerializer instanceof PivotMetaSerializer
                ? new PivotParentSerializer($server->serializerFor($type), $relationshipName, $relation, $server, $pivotSerializer)
                : $server->serializerFor($type);
            $response = IdentifierResponse::forRelationship($parent, $parentSerializer, $relationshipName, $relation->isCountable());

            return $this->linkageResponse($response, $page, $result, $request);
        }

        return IdentifierResponse::forRelationship($parent, $server->serializerFor($type), $relationshipName);
    }

    /**
     * `$parent`'s page of a pivot relation with its pivot values: the related type's
     * provider's pivot query, or for an inverse relation whose provider runs none, the scan
     * of its owners.
     *
     * @param \haddowg\JsonApiBundle\DataProvider\DataProviderInterface<object> $relatedProvider
     *
     * @return PivotCollectionResult<object>|PivotCursorCollectionResult<object>
     */
    private function pivotPage(Server $server, string $type, object $parent, RelationInterface $relation, string $relatedType, \haddowg\JsonApiBundle\DataProvider\DataProviderInterface $relatedProvider, CollectionCriteria $criteria, JsonApiRequestInterface $request): PivotCollectionResult|PivotCursorCollectionResult
    {
        if ($this->readRouter?->scansInverse($relation) === true) {
            return $this->readRouter->inversePages($server, $type, [$parent], $relation, $criteria, $request)[0];
        }

        \assert($relatedProvider instanceof PivotAwareProviderInterface);

        return $relatedProvider->fetchRelatedPivotCollection($relatedType, $parent, $relation, $criteria, $request);
    }

    /**
     * Attaches the page that windowed the linkage, so a page profile (the
     * cursor-pagination profile) is advertised while the body stays links-only (core
     * docs/responses.md), and renders the total a `?withCount=_self_` asked for as the
     * top-level `meta.total`, as a counted collection does.
     *
     * @param PageInterface<mixed>|null $page
     * @param CollectionResult<object>  $result
     */
    private function linkageResponse(IdentifierResponse $response, ?PageInterface $page, CollectionResult $result, JsonApiRequestInterface $request): IdentifierResponse
    {
        if ($page !== null) {
            $response = $response->withPage($page);
        }

        return $request->countsRelationship('_self_') && $result->total !== null
            ? $response->withMeta(['total' => $result->total])
            : $response;
    }

    /**
     * A cursor page's `?withCount=_self_` total, as the top-level `meta.total`. A cursor
     * page has no `meta.page.total` or `last` link to carry it.
     *
     * @param CollectionResult<object> $result
     */
    private function withCursorTotal(RelatedResponse $response, CollectionResult $result): RelatedResponse
    {
        return $result->total === null ? $response : $response->withMeta(['total' => $result->total]);
    }

    /**
     * Supplies the page-1 linkage and its pagination for a windowed to-many relationship
     * (linkage) endpoint OUT-OF-BAND through the relationship-linkage/pagination seams,
     * keyed by the one rendered parent + relation (single-entry maps) — the shared tail
     * of the monomorphic and pivot windowing branches of {@see fetchRelationship()}. No
     * destructive write onto the parent's relation property (which
     * would corrupt a sibling relation sharing the backing column).
     *
     * A paginated relation supplies its page so core emits the relationship object's
     * `first`/`prev`/`next`(/`last`) links in the spec's plain form (the query string
     * mirrors the client's sort/filter; the page strategy appends `page[]`). A relation
     * with no paginator (`pagination(null)`) is filtered/sorted but not sliced — no
     * pagination entry, so no links (the holders were cleared at the top of the read).
     *
     * A cursor (keyset) relation builds its page through the paginator's cursor
     * path ({@see CursorPaginator::fromBoundaries()}, carrying the provider-minted
     * boundary tokens + has-flags) rather than the count-based conveniences (which
     * a {@see CursorPaginator} deliberately answers token-less), so the emitted
     * `prev`/`next` links carry `page[before]`/`page[after]` cursors. A
     * {@see CursorCollectionResult} is windowed-true/total-null by construction,
     * so it flows the same guard as a count-free offset page.
     *
     * Returns the built page (or `null` when the relation supplied none) so the
     * caller can attach it to the {@see IdentifierResponse} via `withPage()` —
     * advertising a page profile (e.g. cursor pagination) on the linkage response
     * exactly as the related endpoint does, while the body stays links-only (core
     * docs/responses.md).
     *
     * @param list<object>             $items  the page-1 linkage members
     * @param CollectionResult<object> $result the provider's windowed fetch result
     *
     * @return PageInterface<mixed>|null
     */
    private function supplyWindowedRelationship(
        object $parent,
        string $relationshipName,
        array $items,
        ?PaginatorInterface $paginator,
        CollectionResult $result,
        bool $wantsCount,
        JsonApiRequestInterface $request,
        QueryParameters $queryParameters,
    ): ?PageInterface {
        $objectId = \spl_object_id($parent);
        $this->relationshipLinkage?->set(new WindowedRelationshipLinkage(
            [$objectId => [$relationshipName => new RelationshipLinkage($items)]],
        ));

        if ($paginator === null || ($result->total === null && !$result->windowed)) {
            return null;
        }

        // A page the client asked to count links to pages that count too.
        $queryString = (new RelatedQuery(
            $request->getSorting() === [] ? null : \implode(',', $request->getSorting()),
            $queryParameters->filter,
        ))->toPlainQueryString(counted: $wantsCount && !$paginator->wantsCount());

        $page = match (true) {
            $result instanceof CursorCollectionResult && $paginator instanceof CursorPaginator => $paginator->fromBoundaries(
                $request,
                $items,
                $result->cursorBefore ?? '',
                $result->cursorAfter ?? '',
                $result->hasMore,
                $result->hasPrevious,
            ),
            $wantsCount && $result->total !== null => $paginator->paginate($request, $items, $result->total),
            default => $paginator->paginateWithoutCount($request, $items, $result->hasMore),
        };

        $this->relationshipPagination?->set(new WindowedRelationshipPagination(
            [$objectId => [$relationshipName => new RelationshipPagination($page, $queryString)]],
        ));

        return $page;
    }

    /**
     * `PATCH`/`POST`/`DELETE /{type}/{id}/relationships/{relationship}` — the
     * relationship-mutation arms (replace / add to / remove from), one shape:
     *  1. load the parent through the read provider (a `404` when absent);
     *  2. resolve the named relation (a JSON:API `404` {@see RelationshipNotExists}
     *     when unknown);
     *  3. validate the request shape against the relation — cardinality (add/remove
     *     only on a to-many → {@see RelationshipTypeInappropriate}, `400`) and
     *     mutability flags ({@see FullReplacementProhibited}/{@see RemovalProhibited},
     *     `403`) — letting core's typed exceptions propagate to the exception
     *     listener as the right status;
     *  4. parse the linkage with core's relationship-endpoint body parser;
     *  5. apply the mutation through the persister's storage-owning relationship
     *     seam ({@see DataPersisterInterface::mutateRelationship()}), which resolves
     *     the linkage ids to the related objects/references, then validate the
     *     changed parent against its entity-level constraints before the commit;
     *  6. render the resulting linkage ({@see IdentifierResponse::forRelationship()},
     *     `200`).
     *
     * The validation lives here (not in the persister) so core owns the request-shape
     * rules and the persister owns only the storage-correct apply — the composition
     * this split settles on.
     */
    private function mutateRelationship(
        UpdateRelationshipOperation|AddToRelationshipOperation|RemoveFromRelationshipOperation $operation,
        JsonApiRequestInterface $body,
        Mode $mode,
    ): IdentifierResponse|MetaResponse|AcceptedResponse|ErrorResponse {
        $this->linkageGuard?->forget();
        $server = $this->server($operation->context());
        $target = $operation->target();
        $type = $target->type;
        $relationshipName = (string) $target->relationship;

        // Mutating a relationship updates its parent: a type that does not expose
        // Update has no relationship mutation, however the request got here.
        if (!$this->exposes($type, Operation::Update, $this->jsonApiRequest($operation->context()))) {
            return ErrorResponse::fromException(new ResourceNotFound());
        }

        $parent = $this->loadParent($type, $target->id);
        if ($parent === null) {
            return ErrorResponse::fromException(new ResourceNotFound());
        }

        $relation = $this->resolveRelation($server, $type, $relationshipName);
        if ($relation === null || !$relation->exposesRelationshipEndpoint()) {
            return ErrorResponse::fromException(new RelationshipNotExists($relationshipName));
        }

        // Add / remove are to-many operations: a POST / DELETE to a to-one
        // relationship endpoint is a cardinality error (400).
        if ($mode !== Mode::Replace && $relation->isToMany() === false) {
            throw new RelationshipTypeInappropriate($relationshipName, 'to-one', 'to-many');
        }

        $linkage = $relation->isToMany()
            ? $body->getRelationshipDataToMany($relationshipName)
            : $body->getRelationshipDataToOne($relationshipName);

        $this->guardMutability($relation, $relationshipName, $linkage, $mode, $body, $parent);

        // A linkage id at a relationship-mutation endpoint is format-validated against
        // the related type's id format exactly as the identical linkage inside a
        // whole-resource write is — so the two surfaces agree (a malformed id 422s
        // before the persister apply, not after). The relation's existing pivot rows
        // are read off the loaded parent so a pivot member already in the relationship
        // validates its MERGED pivot in the update context (a new member stays create
        // context); a Remove carries no pivot, so it reads none.
        $existingPivot = match (true) {
            $mode === Mode::Remove => [],
            $relation instanceof BelongsToMany && $relation->pivotFields() !== [] => $this->providers->forType($type)->fetchRelationshipPivot($type, $parent, $relation),
            RelatedReadRouter::identifiesMembers($relation) && $relation->storedPivotFields() !== [] => LinkRowPivots::stored($relation, $parent, $server, $this->jsonApiRequest($operation->context())),
            default => [],
        };
        // A member the scope hides validates as a new one, as a missing one would.
        if ($existingPivot !== [] && $relation instanceof BelongsToMany && $linkage instanceof ToManyRelationship && $this->linkageGuard !== null) {
            $existingPivot = $this->linkageGuard->visiblePivot($server, $relation, $existingPivot, $linkage, $this->jsonApiRequest($operation->context()));
        }
        $this->validateLinkage($relation, $linkage, $mode, $existingPivot);

        $request = $this->jsonApiRequest($operation->context());
        $written = $this->writtenMeta($server, $type, $body, RequestMetaContext::forRelationship($relationshipName, $mode, self::isAtomic($body)));
        $body = $written->on($body);
        $request = $written->on($request);

        $persister = $this->persisters->forType($type);

        // From the gate on the stored parent (a throw aborts before the persister
        // applies the change) through the storage-correct apply, everything runs in one
        // transaction; the after hook, which may replace the linkage response, runs
        // post-commit. The changed parent is checked again before it commits: it must still
        // pass its entity-level constraints, and the update gate judges it too, so a caller
        // can't hand it to someone the gate would refuse them as. A violation or a refusal
        // rolls the change back, with anything a before hook flushed.
        $parent = WriteTransaction::run($persister, $this->txContext, afterCommit: $this->afterCommit, beforeCommit: $this->beforeCommit, write: $this->withForeignKeyTransactions($server, $persister, [$relation], function () use ($server, $persister, $type, $parent, $relation, $linkage, $mode, $request, $body): object {
            // The gate on the parent as stored runs before any related id is looked up, so a
            // refused caller learns nothing about which of them exist.
            $this->dispatch(new BeforeApplyRelationshipEvent($type, $request, $parent, $relation, $linkage, $mode, $this->serverName($request)));

            // Linkage naming a resource the related endpoint does not serve is rejected as
            // missing, and a replace keeps the members the scope hides. The member-move
            // gates run here, ahead of the before hooks.
            $scopedLinkage = $this->linkageGuard?->scope($server, $parent, $type, $relation, $linkage, $mode, $request, atEndpoint: true) ?? $linkage;
            $this->guardMembership($server, $relation, $scopedLinkage, $mode, $body, $parent, $type);
            $this->guardMovedMembers($server, $persister, $type, $request, $parent, $relation, $scopedLinkage, $mode, $linkage, atEndpoint: true);

            $this->dispatch(new BeforeRelationshipMutateEvent($type, $request, $parent, $relation, $linkage, $mode, $this->serverName($request)));

            // The parents the entity, and each member a to-many write adds or removes, name as
            // they were, before the change applies.
            $this->beforeCommit?->nameParentsOf($server, $type, $parent, $request);
            $members = $this->changedMembers($server, $type, $parent, $relation, $scopedLinkage, $mode, $request);
            $this->nameParentsOfMembers($server, $members, $request);

            // A relation that declares fillUsing() owns how it is written: run it, then
            // save the parent, rather than having the persister write its column. A persister
            // that defers relationship writes holds the change in memory until the
            // BeforeRelationshipCommit subscribers have run.
            $defers = $persister instanceof DefersRelationshipWritesInterface;
            if (!$this->fillsThroughHook($relation)) {
                $parent = $this->mutateMembers($server, $persister, $type, $parent, $relation, $scopedLinkage, $mode, $request, flush: !$defers);
            } else {
                $parent = $this->fillRelationship($server, $persister, $relation, $parent, $scopedLinkage, $mode, $request, endpoint: true);
            }
            $this->validateEntity($server, $type, $parent, creating: false);
            $this->dispatch(new BeforeRelationshipCommitEvent($type, $request, $parent, $relation, $scopedLinkage, $mode, $this->serverName($request)));

            $parent = $this->fillsThroughHook($relation) ? $persister->update($type, $parent) : $parent;
            if (!$parent instanceof AcceptedForProcessing) {
                $this->writeDeferred($persister);
                $this->beforeCommit?->written($server, $type, $parent, $request);
                $this->beforeCommit?->nameParentsOf($server, $type, $parent, $request);
                $this->nameParentsOfMembers($server, $members, $request);
            }

            return $parent;
        }));
        if ($parent instanceof AcceptedForProcessing) {
            return $this->accepted($parent, $server);
        }
        // The write may have changed whether a related row is readable.
        $this->relationshipLinkage?->forgetReadDecisions();
        $this->readRouter?->forget();

        // Render the linkage `GET` on the relationship endpoint serves (unpaginated), not
        // the model's members, which still include the ones the scope hides. A pivot
        // relation reads its members and their pivot values off its rows, as `GET` does,
        // since the model may hold the rows themselves.
        $this->relationshipLinkage?->set(null);
        $relatedType = $relation->relatedTypes()[0] ?? $type;
        $relatedProvider = $relation->isToMany() && $this->providers->supportsType($relatedType) ? $this->providers->forType($relatedType) : null;
        $pivotResult = $relatedProvider instanceof PivotAwareProviderInterface && $relatedProvider->supportsPivot($relatedType, $relation)
            ? $relatedProvider->fetchRelatedPivotCollection($relatedType, $parent, $relation, new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: [])), $request)
            : null;
        $members = $pivotResult !== null
            ? (\is_array($pivotResult->items) ? \array_values($pivotResult->items) : \iterator_to_array($pivotResult->items, false))
            : $this->linkageGuard?->scopedMembers($server, $parent, $relation, $request, $type);
        $this->relationshipLinkage?->setIncluded(match (true) {
            $members !== null => new WindowedRelationshipLinkage([\spl_object_id($parent) => [$relationshipName => new RelationshipLinkage($members)]]),
            !$relation->isToMany() || Polymorphism::of($relation) => $this->includeBatcher?->scopeRelationship($server, $type, $parent, $relation, $request),
            default => null,
        });

        // A type declaring this write's document meta answers a meta-only 200 instead of the
        // linkage, its hooks receiving the parent.
        $documentMeta = $this->documentMeta?->forRelationshipWrite($server, $type, match ($mode) {
            Mode::Add => OperationType::AddRelationship,
            Mode::Remove => OperationType::RemoveRelationship,
            default => OperationType::UpdateRelationship,
        }, $relationshipName);
        $pivotSerializer = $pivotResult !== null
            ? new PivotMetaSerializer($server->serializerFor($relatedType), $pivotResult->pivotMap, $relation, $parent, $this->outputTimezone?->timezone(), source: $this->pivotSource($server, $type, $parent, $relatedProvider), memberEncoder: $this->idEncoders?->encoderFor($relatedType))
            : $this->unqueriedPivot($server, $type, $server->serializerFor($relatedType), $relation, $parent, $relatedProvider, $relatedType);
        $parentSerializer = !$pivotSerializer instanceof PivotMetaSerializer
            ? $server->serializerFor($type)
            : new PivotParentSerializer($server->serializerFor($type), $relationshipName, $relation, $server, $pivotSerializer);
        $response = $documentMeta !== null && !$documentMeta->isEmpty()
            ? MetaResponse::fromMeta([])
            : IdentifierResponse::forRelationship($parent, $parentSerializer, $relationshipName);

        // The after-relationship-mutate hook (post-commit) may replace the linkage
        // response. Deferred to post-commit under an active Atomic Operations batch
        // (replacement inert); fired inline on the single-op path, unchanged.
        $response = $this->deferOrFire(function () use ($type, $request, $parent, $relation, $linkage, $mode, $response): IdentifierResponse|MetaResponse {
            $afterMutate = new AfterRelationshipMutateEvent($type, $request, $parent, $relation, $linkage, $mode, $this->serverName($request));
            $this->dispatch($afterMutate);

            return $afterMutate->response() ?? $response;
        }, $response);

        return $response instanceof MetaResponse && $documentMeta !== null && !$documentMeta->isEmpty() ? $documentMeta->applyTo($response, $request, $parent) : $response;
    }

    /**
     * Enforces the relation's mutability flags for the requested mutation, throwing
     * core's typed `403`s:
     *  - a to-one clear (`data: null`) is a removal — gated by `allowsRemoveFor()`;
     *    a non-null to-one `PATCH` is a replacement — gated by `allowsReplaceFor()`;
     *  - a to-many `PATCH` is a replacement — gated by `allowsReplaceFor()`; a to-many
     *    `POST` add is gated by the relation's per-relation `allowsAddFor()`
     *    endpoint-exposure flag (`cannotAdd()` → `403`); a to-many
     *    `DELETE` is a removal — gated by `allowsRemoveFor()`.
     *
     * Each gate is **request-aware**: a relation the author declared
     * `cannotReplace/cannotAdd/cannotRemove(fn)` resolves its decision against the
     * inbound `$body` request and the loaded `$parent` — so "only admins may replace
     * this relationship" is enforced *here*, on the relationship-mutation endpoint
     * (without this switch the predicates would be silently ignored). An
     * unconditional `cannotX()` still bars every caller; a closure-declared one bars
     * only callers the predicate matches.
     *
     * @param ToOneRelationship|ToManyRelationship $linkage
     *
     * @throws FullReplacementProhibited
     * @throws AdditionProhibited
     * @throws RemovalProhibited
     */
    private function guardMutability(
        RelationInterface $relation,
        string $relationshipName,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        JsonApiRequestInterface $body,
        object $parent,
    ): void {
        if ($linkage instanceof ToOneRelationship) {
            if ($linkage->isEmpty()) {
                if ($relation->allowsRemoveFor($body, $parent) === false) {
                    throw new RemovalProhibited($relationshipName);
                }

                return;
            }

            if ($relation->allowsReplaceFor($body, $parent) === false) {
                throw new FullReplacementProhibited($relationshipName);
            }

            return;
        }

        if ($mode === Mode::Replace && $relation->allowsReplaceFor($body, $parent) === false) {
            throw new FullReplacementProhibited($relationshipName);
        }

        if ($mode === Mode::Add && $relation->allowsAddFor($body, $parent) === false) {
            throw new AdditionProhibited($relationshipName);
        }

        if ($mode === Mode::Remove && $relation->allowsRemoveFor($body, $parent) === false) {
            throw new RemovalProhibited($relationshipName);
        }
    }

    /**
     * Refuses a to-many replace that changes the members of a relation declaring
     * `cannotChangeMembership()`, against the members the store holds now. It runs on
     * the scoped linkage, which keeps the members the scope hides, so a client listing
     * exactly the members it can see leaves the set unchanged.
     *
     * The bundle writes every association itself, outside core's
     * `AbstractResource::hydrateRelationship()`, so core's own check never runs for it.
     *
     * @throws MembershipChangeProhibited
     */
    private function guardMembership(
        Server $server,
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        JsonApiRequestInterface $body,
        object $parent,
        string $type,
    ): void {
        if ($mode !== Mode::Replace
            || !$linkage instanceof ToManyRelationship
            || !$relation instanceof GuardsMembershipInterface
            || $relation->allowsMembershipChangeFor($body, $parent)) {
            return;
        }

        $current = $this->readRouter?->readsByForeignKey($relation) === true
            ? $this->foreignKeyMembers($server, $type, $parent, $relation, $body)
            : CurrentMembers::of($server, $this->providers, $parent, $type, $relation, $body);
        $relation->assertMembershipUnchanged($body, $parent, $current, $linkage);
    }

    /**
     * Loads every relation the read of `$entities` renders data for through the
     * provider-agnostic {@see RelatedIncludeBatcher}, on the operation's own server, and
     * installs the scoped to-many linkage it returns into the request-scoped linkage
     * holder, so `included` and linkage `data` match the related endpoint. Also batches
     * includes so they do not N+1.
     *
     * The orchestrator resolves the right provider per relation itself.
     *
     * @param list<object> $entities
     */
    private function preloadIncludes(array $entities, string $type, ?JsonApiRequestInterface $request, ?Server $server = null): void
    {
        if ($request !== null && $server !== null) {
            $this->assertInMemoryRelatedObjects($type, $entities, $request, $server);
        }
        if ($request !== null) {
            $this->markPreloaded($entities);
        }

        if ($request === null || $entities === [] || $this->includeBatcher === null) {
            return;
        }

        // The windowed pages installed just before are what renders for those relations,
        // so the walk descends into them.
        $this->relationshipLinkage?->setIncluded(null);
        $linkage = $this->includeBatcher->preload($entities, $type, $request, $server, $this->relationshipLinkage);

        $this->installIncluded($linkage);
    }

    /**
     * Installs the linkage and first pages the include walk just loaded, and records the
     * profiles those pages activate.
     */
    private function installIncluded(?WindowedRelationshipLinkage $linkage): void
    {
        if ($linkage !== null && $this->relationshipLinkage === null) {
            throw new \LogicException('The scoped include linkage cannot be rendered: no RequestScopedRelationshipLinkage is wired into the CrudOperationHandler.');
        }

        $this->relationshipLinkage?->setIncluded($linkage);

        $pagination = $this->includeBatcher?->pagination();
        $this->relationshipPagination?->setIncluded($pagination);
        foreach ($pagination?->activatedProfiles() ?? [] as $profile) {
            $this->includeProfiles[$profile->uri()] = $profile;
        }
    }

    /**
     * The in-memory store renders relations straight off its models, so a model holding
     * a raw id where a related object belongs is caught here, before core renders it as
     * an identifier with an empty `id`. Doctrine maps relations to associations, so it
     * needs no such check.
     *
     * @param list<object>                  $entities
     * @param list<RelationInterface>|null $relations the relations to check; every readable one when null
     */
    private function assertInMemoryRelatedObjects(string $type, array $entities, JsonApiRequestInterface $request, Server $server, ?array $relations = null): void
    {
        if ($entities === [] || !$this->providers->supportsType($type)) {
            return;
        }

        $provider = $this->providers->forType($type);
        if ($provider instanceof InMemoryDataProvider) {
            $router = $this->readRouter;
            $provider->assertRelatedObjects(
                $entities,
                $relations ?? $this->types->readableRelationsFor($server, $type, $request),
                $request,
                // A computed value is read once and shared with the include walk, and a
                // relation the authorizer withholds renders nothing to check.
                $router === null ? null : static fn(object $entity, RelationInterface $relation): mixed => $router->relationValue($entity, $relation, $request),
                static fn(object $entity, RelationInterface $relation): bool => RelatedReadRouter::readableParents($server, [$entity], $relation, $request) !== [],
            );
        }
    }

    /**
     * {@see preloadIncludes()} for a polymorphic page: the members are grouped by the
     * type they render as and each group's tree is loaded on `$server`.
     *
     * @param list<object>       $items
     * @param array<int, string> $types the type a member renders as, keyed by object id,
     *                                  when its object can't say
     */
    private function preloadPolymorphic(RelationInterface $relation, array $items, JsonApiRequestInterface $request, Server $server, array $types = []): void
    {
        if ($items === [] || $this->includeBatcher === null) {
            return;
        }

        // A to-many page may hold any of the relation's types, so it renders to the smallest
        // of their depth caps. A to-one target renders to its own type's.
        $this->preloadGroups($this->groupByRenderedType($relation, $items, $server, $types), $request, $server, $relation->isToMany() ? $relation->relatedTypes() : null);
    }

    /**
     * `$items` grouped by the type each renders as.
     *
     * @param list<object>       $items
     * @param array<int, string> $types the type a member renders as, keyed by object id,
     *                                  when its object can't say
     *
     * @return array<string, list<object>>
     */
    private function groupByRenderedType(RelationInterface $relation, array $items, Server $server, array $types = []): array
    {
        $groups = [];
        foreach ($items as $item) {
            if (isset($types[\spl_object_id($item)])) {
                $groups[$types[\spl_object_id($item)]][] = $item;

                continue;
            }

            $serializer = $relation->resolveSerializer($item, $server);
            if ($serializer !== null) {
                $groups[$serializer->getType($item)][] = $item;
            }
        }

        return $groups;
    }

    /**
     * Loads the relations of primary resources of several types, keyed by type.
     *
     * @param array<string, list<object>> $groups
     * @param list<string>|null           $candidateTypes the types the page may hold, when it is a polymorphic to-many's
     */
    private function preloadGroups(array $groups, JsonApiRequestInterface $request, Server $server, ?array $candidateTypes = null): void
    {
        foreach ($groups as $type => $members) {
            $this->assertInMemoryRelatedObjects($type, $members, $request, $server);
            $this->markPreloaded($members);
        }

        if ($this->includeBatcher === null) {
            return;
        }

        $this->relationshipLinkage?->setIncluded(null);
        $linkage = $this->includeBatcher->preloadGrouped($groups, $request, $server, candidateTypes: $candidateTypes);

        $this->installIncluded($linkage);
    }

    /**
     * @param list<object> $entities
     */
    private function markPreloaded(array $entities): void
    {
        foreach ($entities as $entity) {
            $this->preloaded[\spl_object_id($entity)] = true;
        }
    }

    /**
     * Installs the per-render count seam for a read of `$type` over its fetched
     * `$items`: the {@see RelationCountBatcher} runs ONE grouped count per
     * `?withCount`-named countable relation across the whole page (no N+1), and the
     * batched map is swapped into the request-scoped holder the memoized Server
     * renders through, so core emits `meta.total` on each relationship object the
     * request named.
     *
     * Called on every read (single resource, collection, related collection) so it
     * also CLEARS the holder (installs `null`) when the request named no
     * `?withCount` — a prior request's counts never leak into this render. A no-op
     * when the seam is not wired (the batcher/holder are optional) or there is no
     * request to read `?withCount` from.
     *
     * @param list<object> $items the fetched page whose relationship counts to batch
     */
    private function applyRelationshipCounts(Server $server, string $type, array $items, ?JsonApiRequestInterface $request): void
    {
        if ($this->countBatcher === null || $this->relationshipCount === null) {
            return;
        }

        $this->relationshipCount->set(
            $request === null ? null : $this->countBatcher->batch($server, $type, $items, $request),
        );
    }

    /**
     * {@see applyRelationshipCounts()} for primary resources of several types: each type
     * counts its own `?withCount` relations over its members, and the maps merge.
     *
     * @param array<string, list<object>> $groups
     */
    private function applyGroupedRelationshipCounts(Server $server, array $groups, JsonApiRequestInterface $request): void
    {
        if ($this->countBatcher === null || $this->relationshipCount === null) {
            return;
        }

        $counts = [];
        foreach ($groups as $type => $members) {
            $counts[] = $this->countBatcher->batch($server, $type, $members, $request);
        }

        $this->relationshipCount->set(BatchedRelationshipCount::merge(...$counts));
    }

    /**
     * Installs the per-render relationship-window seam for a read of `$type` over
     * its fetched `$items` under the Relationship Queries profile:
     * the {@see RelationshipWindowBatcher} windows each rendered to-many relation to
     * page 1 of its `relatedQuery`-ordered/filtered set and supplies that page-1 LINKAGE
     * + relationship-object PAGINATION out-of-band — WITHOUT writing the page back onto
     * each parent — and both maps are swapped into their request-scoped
     * holders the memoized Server renders through, so core emits the windowed linkage and
     * the relationship object's pagination links in plain form while a column-sharing
     * bystander relation still renders its own membership.
     *
     * Called on every read so it also CLEARS the holders (installs `null`) when the
     * request did not negotiate the profile — a prior profile request's pages never
     * leak into this render. A no-op when the seam is not wired (the batcher/holders
     * are optional) or there is no request to read the profile/relatedQuery from.
     *
     * Returns the distinct profiles the windowed included pages activate (a
     * cursor-paginated included relation activates the cursor-pagination profile), so
     * the caller can surface them into the document's applied set even when the primary
     * page does not carry them; empty when no included page activates a profile.
     *
     * @param list<object> $items the fetched page whose rendered to-many relations to window
     *
     * @return list<\haddowg\JsonApi\Schema\Profile\ProfileInterface>
     */
    private function applyRelationshipWindows(Server $server, string $type, array $items, ?JsonApiRequestInterface $request): array
    {
        if ($this->windowBatcher === null || $this->relationshipPagination === null) {
            return [];
        }

        $result = $request === null ? null : $this->windowBatcher->batch($server, $type, $items, $request);

        $this->relationshipPagination->set($result?->pagination);
        $this->relationshipLinkage?->set($result?->linkage);

        return $result?->pagination?->activatedProfiles() ?? [];
    }

    /**
     * Wraps `$serializer` in a {@see PivotLinkageParentSerializer} so a primary-resource
     * document renders each `belongsToMany` pivot relation's per-member `meta.pivot` on
     * the linkage in its relationships block, wherever that relation's linkage data
     * renders. The resources included below the primary level render
     * their own pivot relations the same way, at every include path the include walk
     * loaded ({@see pivotLinkageAt()}). Returns `$serializer` untouched (zero
     * overhead) when no rendered resource has such a relation or no request is available.
     *
     * Every readable pivot relation is rebound, whatever makes its linkage data render
     * for THIS request: an include (default-includes honoured), `withData()`, a value
     * already loaded on the model, or a relation with no links to render instead. The
     * related type's {@see PivotAwareProviderInterface} supplies the stored values, which
     * the Doctrine and in-memory providers both read; computed pivot fields render
     * everywhere.
     *
     * For each relation it binds a {@see PivotMapBatch} holding the pivot values the
     * relation's pages were read with, and reading the rest for the whole page in ONE
     * statement (no N+1) the first time a member's pivot renders, so a links-only linkage
     * reads nothing. The decorator slices each
     * relation's map to a parent's own entry (keyed by the member's id) at render time,
     * so the map composes with any linkage windowing or filtering for free.
     *
     * Composes with the Relationship-Queries windowed-profile path
     * ({@see applyRelationshipWindows()}, run just BEFORE this): that windows a pivot
     * relation's linkage to page 1, and because the map is keyed by member id the
     * {@see PivotMetaSerializer} looks up only the windowed members — pivot rides the
     * windowed page unchanged. (A pre-existing, separate boundary of that path is that a
     * relation the Doctrine batcher cannot window — a non-association/computed column or a
     * composite-id target, {@see \haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineDataProvider::isBatchableAssociation()}
     * — falls back to its own unwindowed linkage; the pivot map composes with whichever
     * linkage renders either way. That fallback is unrelated to pivot.)
     *
     * @param list<object> $items the fetched page whose pivot relations to render
     */
    private function withPivotLinkage(Server $server, string $type, array $items, SerializerInterface $serializer, ?JsonApiRequestInterface $request): SerializerInterface
    {
        if ($request === null) {
            return $serializer;
        }

        return $this->pivotLinkageAt($server, $type, $items, $serializer, $request, '', $this->includeBatcher?->includedLevels() ?? []);
    }

    /**
     * {@see withPivotLinkage()} for primary resources of several types, keyed by type: a
     * resolver that renders each type through its pivot-aware serializer, or `$server`
     * when no type needs one.
     *
     * @param array<string, list<object>> $groups
     */
    private function withGroupedPivotLinkage(Server $server, array $groups, JsonApiRequestInterface $request): SerializerResolverInterface
    {
        $levels = $this->includeBatcher?->includedLevels() ?? [];

        $serializers = [];
        foreach ($groups as $type => $members) {
            if (!$server->hasSerializerFor($type)) {
                continue;
            }
            $plain = $server->serializerFor($type);
            $decorated = $this->pivotLinkageAt($server, $type, $members, $plain, $request, '', $levels);
            if ($decorated !== $plain) {
                $serializers[$type] = $decorated;
            }
        }

        if ($serializers === []) {
            return $server;
        }

        $type = \array_key_first($serializers);

        return new PivotSubstitutingResolver($server, $type, $serializers[$type], $serializers);
    }

    /**
     * {@see withPivotLinkage()} for the resources of `$type` rendered at include path
     * `$basePath` (`''` for the primary resources). An included relation whose related
     * resources render pivot relations of their own, at any depth, renders them through
     * the decorator built for its path, over the parents the include walk loaded there.
     * Each pivot map is read once per path for every parent at it.
     *
     * @param list<object>                                $items  the resources rendered at `$basePath`
     * @param array<string, array<string, list<object>>> $levels the resources the include walk loaded, keyed by include path then type
     * @param string|null                                 $only   when `$serializer` renders other types too, the one type whose resources it rebinds
     */
    private function pivotLinkageAt(Server $server, string $type, array $items, SerializerInterface $serializer, JsonApiRequestInterface $request, string $basePath, array $levels, ?string $only = null): SerializerInterface
    {
        if ($items === []) {
            return $serializer;
        }

        $defaults = \array_flip($serializer->getDefaultIncludedRelationships($items[0]));

        $relations = [];
        $maps = [];
        $nested = [];
        foreach ($this->types->readableRelationsFor($server, $type, $request) as $relation) {
            $included = $request->isIncludedRelationship($basePath, $relation->name(), $defaults);

            if ($included) {
                $childPath = $basePath === '' ? $relation->name() : $basePath . '.' . $relation->name();
                $serializers = [];
                foreach ($levels[$childPath] ?? [] as $childType => $children) {
                    if (!$server->hasSerializerFor($childType)) {
                        continue;
                    }
                    $plain = $server->serializerFor($childType);
                    $decorated = $this->pivotLinkageAt($server, $childType, $children, $plain, $request, $childPath, $levels);
                    if ($decorated !== $plain) {
                        $serializers[$childType] = $decorated;
                    }
                }
                if ($serializers !== []) {
                    $nested[$relation->name()] = ['relation' => $relation, 'serializers' => $serializers];
                }
            }

            // Only a belongsToMany carries pivot fields; a relation whose related type
            // has no pivot-aware provider (or no pivot association) contributes nothing.
            if (!$relation instanceof BelongsToMany) {
                continue;
            }

            $relatedType = $relation->relatedTypes()[0] ?? null;
            if ($relatedType === null || !$this->providers->supportsType($relatedType)) {
                continue;
            }

            $relatedProvider = $this->providers->forType($relatedType);
            $stored = $relatedProvider instanceof PivotAwareProviderInterface && PivotFields::readsStored($relatedProvider, $relation);
            if (!$stored && !PivotFields::hasComputed($relation)) {
                continue;
            }

            // Every member of a pivot relation's linkage carries its `meta.pivot`, whatever
            // makes the data render: an include, withData(), a value already loaded on the
            // model or a relation with no links to render instead. The map is read only
            // once a member's pivot renders, then for every parent at this path at once.
            $relations[$relation->name()] = $relation;
            // The served `$type` (the document being rendered) keys the batched map's
            // outer key by the parent serializer's OWN encoder — never reverse-resolved
            // from the entity class, which would diverge for a multi-type-backed entity
            // whose served type carries a different id encoder (BLOCKER).
            // Without pivot storage there is no map: the computed fields render off each parent.
            $maps[$relation->name()] = $stored
                ? new PivotMapBatch(
                    fn(array $parents): array => $this->readRouter?->scansInverse($relation) === true
                        ? $this->readRouter->inversePivotMaps($server, $type, $parents, $relation, $request)
                        : $relatedProvider->fetchRelatedPivotMapBatch($type, $relatedType, $parents, $relation),
                    $items,
                    $relatedProvider::class,
                    $this->idEncoders?->encoderFor($type),
                    $this->idEncoders?->encoderFor($relatedType),
                    $this->loadedPivotMaps($type, $relation, $items),
                )
                : null;
        }

        if ($relations === [] && $nested === []) {
            return $serializer;
        }

        return new PivotLinkageParentSerializer($serializer, $server, $relations, $maps, $this->outputTimezone?->timezone(), $nested, $only);
    }

    /**
     * The pivot values the pages of `$relation` read in this operation loaded with each of
     * `$items`, keyed by parent object id, so a member renders them without a second read.
     *
     * @param list<object> $items
     *
     * @return array<int, array<array-key, array<string, mixed>>>
     */
    private function loadedPivotMaps(string $type, RelationInterface $relation, array $items): array
    {
        if ($this->readRouter === null) {
            return [];
        }

        $loaded = [];
        foreach ($items as $item) {
            $map = $this->readRouter->loadedPivotMap($type, $relation->name(), $item);
            if ($map !== null) {
                $loaded[\spl_object_id($item)] = $map;
            }
        }

        return $loaded;
    }

    /**
     * The parent of `$type` whose pivot rows `$provider` read, named when a member has none.
     */
    private function pivotSource(Server $server, string $type, object $parent, object $provider): PivotRowSource
    {
        return new PivotRowSource($type, $server->serializerFor($type)->getId($parent), $provider::class);
    }

    /**
     * `$related` decorated so a pivot relation read without a pivot query renders each
     * member's `meta.pivot`: the stored values its provider reads through
     * {@see PivotAwareProviderInterface::fetchRelatedPivotMap()} beside the computed fields,
     * or the computed fields alone where nothing is stored. A relation with no pivot fields
     * keeps `$related`.
     */
    private function unqueriedPivot(Server $server, string $type, SerializerInterface $related, RelationInterface $relation, object $parent, ?object $relatedProvider, string $relatedType): SerializerInterface
    {
        if ($relatedProvider instanceof PivotAwareProviderInterface && PivotFields::readsStored($relatedProvider, $relation)) {
            return new PivotMetaSerializer($related, $relatedProvider->fetchRelatedPivotMap($type, $relatedType, $parent, $relation), $relation, $parent, $this->outputTimezone?->timezone(), source: $this->pivotSource($server, $type, $parent, $relatedProvider), memberEncoder: $this->idEncoders?->encoderFor($relatedType));
        }

        return PivotFields::hasComputed($relation)
            ? new PivotMetaSerializer($related, [], $relation, $parent, $this->outputTimezone?->timezone(), computedOnly: true)
            : $related;
    }

    /**
     * Loads the parent resource of `$type` through the read provider, or `null`
     * when the id is absent or no such resource exists.
     */
    private function loadParent(string $type, ?string $id): ?object
    {
        if ($id === null) {
            return null;
        }

        return $this->providers->forType($type)->fetchOne($type, $id);
    }

    /**
     * Applies the parent type's read-security gate to a related / relationship read.
     *
     * A related (`GET /{type}/{id}/{rel}`) or relationship (`GET …/relationships/{rel}`)
     * read reaches the parent through {@see loadParent()} — the same single-resource
     * fetch the primary read gates at {@see AfterFetchOneEvent} (so a `securityRead`
     * expression denies it with a `403`). Dispatching the **same** event here closes
     * the gap where a read-gated resource was reachable via its relationship endpoints,
     * and keeps the served OpenAPI document faithful: core's projector reports these
     * related reads as secured iff `FetchOne` is, and now the runtime enforces it
     * identically (the parent IS fetched as a single resource). The response-shaping
     * read hook is not consumed here — the related/relationship path renders the
     * related value(s), not the parent — so only the security gate is observed; a
     * subscriber that replaces the response has its replacement (harmlessly) ignored
     * on this path. A no-op when no JSON:API request is available (a programmatic
     * dispatch) or no dispatcher is wired.
     */
    private function gateParentRead(string $type, object $parent, OperationContext $context): void
    {
        $request = $context->httpRequest();
        if (!$request instanceof JsonApiRequestInterface) {
            return;
        }

        $this->dispatch(new AfterFetchOneEvent($type, $request, $parent, $this->serverName($request)));
    }

    /**
     * Gates a related read (`GET /{type}/{id}/{rel}`). A relation declaring its own
     * read security ({@see RelationInterface::securityRead()}) OVERRIDES the parent's
     * read gate — it may be more *or* less permissive than the resource it hangs off —
     * by dispatching the relation-scoped {@see BeforeFetchRelatedEvent} (which the
     * security subscriber evaluates against the relation's expression). A relation that
     * declares none inherits the parent type's read gate unchanged ({@see gateParentRead()}).
     */
    private function gateRelatedRead(string $type, object $parent, RelationInterface $relation, OperationContext $context): void
    {
        if ($relation->securityRead() === null) {
            $this->gateParentRead($type, $parent, $context);

            return;
        }

        $request = $context->httpRequest();
        if (!$request instanceof JsonApiRequestInterface) {
            return;
        }

        $this->dispatch(new BeforeFetchRelatedEvent($type, $request, $parent, $relation, $this->serverName($request)));
    }

    /**
     * Gates a relationship-linkage read (`GET /{type}/{id}/relationships/{rel}`). The
     * read twin of {@see gateRelatedRead()}: a relation declaring its own read security
     * overrides the parent's gate via {@see BeforeFetchRelationshipEvent}; otherwise the
     * parent's read gate applies unchanged.
     */
    private function gateRelationshipRead(string $type, object $parent, RelationInterface $relation, OperationContext $context): void
    {
        if ($relation->securityRead() === null) {
            $this->gateParentRead($type, $parent, $context);

            return;
        }

        $request = $context->httpRequest();
        if (!$request instanceof JsonApiRequestInterface) {
            return;
        }

        $this->dispatch(new BeforeFetchRelationshipEvent($type, $request, $parent, $relation, $this->serverName($request)));
    }

    /**
     * Refuses a to-many related or relationship read the way `GET /{type}` would refuse
     * the related type's collection: a list is shown whole or not at
     * all. A polymorphic to-many is refused when any of its types refuses the caller.
     */
    private function gateRelatedCollection(RelationInterface $relation): void
    {
        // A read permission the relation declares replaces the related type's collection
        // gate, and the relation's own read gate has already enforced it.
        $refused = $this->relationshipLinkage?->refusedRelatedRead($relation);
        if ($refused !== null) {
            throw new \Symfony\Component\Security\Core\Exception\AccessDeniedException(\sprintf(
                'Access denied to the collection of the JSON:API type "%s".',
                $refused,
            ));
        }
    }

    /**
     * Resolves the declared, non-hidden relation named `$name` on `$type`'s
     * resource, or `null` when the type is a bare pair (no field inventory) or has
     * no such relationship — the handler maps a `null` to a JSON:API `404`.
     */
    private function resolveRelation(Server $server, string $type, string $name): ?RelationInterface
    {
        return $this->types->relationNamed($server, $type, $name);
    }

    /**
     * The current JSON:API request from the operation context, for the relation's
     * value reader (a custom `extractUsing()` extractor may consult it).
     */
    /**
     * Validates the `meta` a write sent against what its type declares: the request
     * document's top-level `meta` for the write `$context` names, and for a create or an
     * update the resource object's `data.meta`. A member the declaration does not name, or a
     * value it refuses, is a `422` at `/meta/<member>` or `/data/meta/<member>`. Returns the
     * typed values, which the caller puts on the requests the hydrator and the hooks read.
     *
     * @throws ValidationFailed
     */
    private function writtenMeta(Server $server, string $type, JsonApiRequestInterface $body, RequestMetaContext $context, ?OperationType $resourceWrite = null): WrittenMeta
    {
        if ($this->requestMeta === null) {
            return new WrittenMeta();
        }

        $document = RequestMetaResolver::documentMetaOf($body);
        $shape = $this->requestMeta->forWrite($server, $type, $context);
        $errors = RequestMetaResolver::errors($this->validator, $shape, $document, '/meta', true, $body);

        $resourceShape = null;
        $resource = null;
        if ($resourceWrite !== null) {
            $data = $body->getResource();
            $resource = \is_array($data) && \array_key_exists('meta', $data) ? $data['meta'] : null;
            $resourceShape = $this->requestMeta->forResource($server, $type, MetaContext::write($resourceWrite, $context->isAtomic()));
            $errors = [...$errors, ...RequestMetaResolver::errors($this->validator, $resourceShape, $resource, '/data/meta', $resourceWrite === OperationType::Create, $body)];
        }
        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        // A type declaring no request meta or resource meta for the write leaves that side of
        // the typed meta empty, as an action's requestMeta() is; the raw meta stays on the
        // request.
        return new WrittenMeta(
            \is_array($document) && !$shape->isEmpty() ? $shape->values($document, true, $body) : [],
            $resourceShape !== null && !$resourceShape->isEmpty() && \is_array($resource) ? $resourceShape->values($resource, $resourceWrite === OperationType::Create, $body) : [],
        );
    }

    /**
     * Whether the request is one operation of an Atomic Operations batch.
     */
    private static function isAtomic(JsonApiRequestInterface $request): bool
    {
        return $request->getAttribute(RequestMetaResolver::ATOMIC_ATTRIBUTE) === true;
    }

    /**
     * Hands `data.meta` to the declared members' `fillUsing()` hooks for a type whose
     * hydrator is not a resource, which applies them itself while it hydrates.
     */
    private function fillResourceMeta(Server $server, string $type, object $entity, JsonApiRequestInterface $body, bool $creating): object
    {
        if ($this->requestMeta === null || $server->hydratorFor($type) instanceof AbstractResource) {
            return $entity;
        }
        $data = $body->getResource();
        $meta = \is_array($data) ? ($data['meta'] ?? null) : null;
        if (!\is_array($meta) || $meta === []) {
            return $entity;
        }
        $shape = $this->requestMeta->forResource($server, $type, MetaContext::write($creating ? OperationType::Create : OperationType::Update, self::isAtomic($body)));
        $filled = $shape->isEmpty() ? $entity : $shape->fill($entity, $meta, $creating, $body);

        return \is_object($filled) ? $filled : $entity;
    }

    private function jsonApiRequest(OperationContext $context): JsonApiRequestInterface
    {
        $request = $context->httpRequest();
        \assert($request instanceof JsonApiRequestInterface);

        return $request;
    }

    private function create(CreateResourceOperation $operation): DataResponse|AcceptedResponse
    {
        $this->linkageGuard?->forget();
        $server = $this->server($operation->context());
        $type = $operation->target()->type;
        $body = $operation->body();
        $request = $this->jsonApiRequest($operation->context());

        // The response renders the created resource, so its `relatedQuery` is checked
        // before anything is stored.
        $this->windowBatcher?->check($server, $type, $request);

        ReadOnlyAttributeGuard::check($server, $this->types->resourceFor($server, $type), $body, creating: true);
        ReadOnlyRelationshipGuard::check($server, $this->types->resourceFor($server, $type), $body, creating: true);
        // The hydrator reads the body and the hooks the request, so both carry the defaults.
        $resource = $this->types->resourceFor($server, $type);
        $body = $resource?->withCreateDefaults($body) ?? $body;
        $request = $resource?->withCreateDefaults($request) ?? $request;
        $this->validate($server, $type, $body, creating: true);

        // The typed meta goes on both requests, for the hydrator and the hooks.
        $written = $this->writtenMeta($server, $type, $body, RequestMetaContext::forOperation(OperationType::Create, self::isAtomic($body)), OperationType::Create);
        $body = $written->on($body);
        $request = $written->on($request);

        $persister = $this->persisters->forType($type);
        $serializer = $server->serializerFor($type);

        // Embedded relationships are stripped from the body so core hydrates only
        // attributes + id; the persister then sets the associations (resolving
        // linkage ids → managed references / stored objects) so a typed entity
        // never has a scalar id assigned to an association property.
        $relationships = $this->extractRelationships($server, $type, $body, creating: true);

        $entity = $this->instantiate($server, $persister, $type, $request);

        // From the first association applied to the persister's write, everything runs in
        // one transaction, so a flush a before hook makes is undone when a later step throws.
        $entity = WriteTransaction::run($persister, $this->txContext, afterCommit: $this->afterCommit, beforeCommit: $this->beforeCommit, write: $this->withForeignKeyTransactions($server, $persister, \array_column($relationships, 'relation'), function () use ($server, $persister, $type, $entity, $relationships, $body, $request): object {
            return $this->createWrite($server, $persister, $type, $entity, $relationships, $body, $request);
        }));
        // The write may have changed whether a related row is readable.
        $this->relationshipLinkage?->forgetReadDecisions();
        $this->readRouter?->forget();

        // The persister accepted the write for asynchronous processing (it dispatched
        // the work instead of committing) — render a `202 Accepted` pointing at the
        // job resource, not the `201` a synchronous create renders.
        // The post-commit include/window/count wiring and the After* hooks below do not
        // apply (no resource was persisted), so the branch returns here.
        if ($entity instanceof AcceptedForProcessing) {
            return $this->accepted($entity, $server, $type, OperationType::Create, $request);
        }

        // A write response is the SAME DataResponse::fromResource VO a read renders,
        // so it honours the Relationship Queries profile and ?withCount identically:
        // window each rendered to-many relation to page 1 of its relatedQuery-ordered/
        // filtered set, and install the ?withCount batched counts — mirroring the read
        // arms exactly (the entity is already persisted/flushed here). Gated the same
        // (only a relation whose data renders — included or withData — is windowed),
        // and the window fills the out-of-band linkage seam, so writes inherit the
        // no-parent-mutation behaviour for free. Both are no-ops when the profile is
        // not negotiated / no ?withCount was named.
        $this->applyRelationshipWindows($server, $type, [$entity], $request);
        // A write response honours ?include too: load the relations it renders, scoped
        // and batched as a fetch does.
        $this->preloadIncludes([$entity], $type, $request, $server);
        $this->applyRelationshipCounts($server, $type, [$entity], $request);
        // Pivot relations render their meta.pivot as a fetch renders them.
        $serializer = $this->withPivotLinkage($server, $type, [$entity], $serializer, $request);

        $response = DataResponse::fromResource($entity, $serializer)->withStatus(201);

        // A Location names `/{uriType}/{id}`, so it is sent only when the type serves that
        // URL: a type with no fetch-one route, or a singleton, has nothing there.
        if ($this->exposes($type, Operation::FetchOne, $request) && !$this->isSingleton($type, $request)) {
            // A bare pair has no resource, so its segment is the type.
            $uriType = $this->types->resourceFor($server, $type)?->uriType() ?? $type;
            // The same base the body's links use.
            $baseUri = \haddowg\JsonApi\Server\RequestBaseUri::resolve($server->baseUri(), $request->getUri());
            $response = $response->withHeader('Location', $baseUri . '/' . $uriType . '/' . $serializer->getId($entity));
        }

        // After-create then after-save hooks (post-commit) may replace the 201;
        // after-save fires last, so it has the final word. Under an active Atomic
        // Operations batch the dispatch is deferred to post-commit (and the
        // replacement is inert — the aggregate result wins); on the single-op path
        // (inactive/absent context) it fires inline, unchanged.
        return $this->deferOrFire(function () use ($type, $request, $entity, $response): DataResponse {
            $afterCreate = new AfterCreateEvent($type, $request, $entity, $this->serverName($request));
            $this->dispatch($afterCreate);
            $response = $afterCreate->response() ?? $response;

            $afterSave = new AfterSaveEvent($type, $request, $entity, true, $this->serverName($request));
            $this->dispatch($afterSave);

            return $afterSave->response() ?? $response;
        }, $response);
    }

    /**
     * The create's write steps, run in its transaction: the body's relationships, hydration,
     * entity validation, the before hooks and the persister's create.
     *
     * @param list<array{relation: RelationInterface, linkage: ToOneRelationship|ToManyRelationship}> $relationships
     */
    private function createWrite(Server $server, DataPersisterInterface $persister, string $type, object $entity, array $relationships, JsonApiRequestInterface $body, JsonApiRequestInterface $request): object
    {
        // Apply the embedded associations BEFORE core hydrates, so a flattened `on()`
        // attribute (which hydrates AFTER relationships and reads its owner off the
        // parent) sees a related model associated in the SAME request body.
        // Relationships are still stripped from the hydrate body, so core's
        // hydrateRelationships() stays a no-op (no scalar-id assignment).
        // A foreign key holds the parent's id, which a new parent has only once it is
        // created, so those relations are written after it.
        $members = $this->changedBodyMembers($server, $type, $entity, $relationships, $request, creating: true);
        $this->nameParentsOfMembers($server, $members, $request);

        $deferred = \array_values(\array_filter($relationships, fn(array $relationship): bool => $this->readRouter?->readsByForeignKey($relationship['relation']) === true));
        $relationships = \array_values(\array_filter($relationships, fn(array $relationship): bool => $this->readRouter?->readsByForeignKey($relationship['relation']) !== true));
        // A deferred relation's own mutate gate, and the rows it takes from another parent,
        // are gated here, before any hook runs and before the parent is stored.
        foreach ($deferred as $relationship) {
            $this->dispatch(new BeforeEmbeddedRelationshipWriteEvent($type, $request, $entity, $relationship['relation'], $relationship['linkage'], true, $this->serverName($request)));
            $moving = $this->linkageGuard?->scope($server, $entity, $type, $relationship['relation'], $relationship['linkage'], Mode::Replace, $body, true)
                ?? $relationship['linkage'];
            $this->guardMovedMembers($server, $persister, $type, $request, $entity, $relationship['relation'], $moving, Mode::Replace, $relationship['linkage'], atEndpoint: false, newParent: true);
        }
        $entity = $this->applyRelationships($server, $persister, $type, $entity, $relationships, $body, $request, creating: true);

        // As on update: an `on()` attribute writes onto the target its relation's related
        // endpoint serves, so scope the hops below the relations this body set.
        if ($this->includeBatcher !== null) {
            $this->relationshipLinkage?->setIncluded(
                $this->includeBatcher->scopeEagerLoads($server, $type, $entity, $request, $this->bodyRelationshipNames($body)),
            );
        }

        $entity = $server->hydratorFor($type)->hydrate($this->datesForStorage($this->types->resourceFor($server, $type), $persister, $entity, $this->withoutRelationships($body)), $entity);
        \assert(\is_object($entity));
        $entity = $this->fillResourceMeta($server, $type, $entity, $body, creating: true);

        $this->validateEntity($server, $type, $entity, creating: true);

        // Before-save then before-create hooks: a subscriber/hook may mutate the
        // entity (persisted by the flush below) or throw to abort (the throw
        // propagates to the ExceptionListener, so the persister never runs and
        // nothing commits). The create gate runs first, at BeforeSave.
        $this->dispatch(new BeforeSaveEvent($type, $request, $entity, true, $this->serverName($request)));
        $this->dispatch(new BeforeCreateEvent($type, $request, $entity, $this->serverName($request)));

        $entity = $persister->create($type, $this->unionsForStorage($this->types->resourceFor($server, $type), $persister, $entity, $body, creating: true));
        if ($entity instanceof AcceptedForProcessing) {
            return $entity;
        }

        if ($deferred !== []) {
            $entity = $this->applyRelationships($server, $persister, $type, $entity, $deferred, $body, $request, creating: true, gated: true);
        }
        $this->writeDeferred($persister);

        $this->beforeCommit?->written($server, $type, $entity, $request, creating: true, primary: true);
        $this->beforeCommit?->nameParentsOf($server, $type, $entity, $request);
        $this->nameParentsOfMembers($server, $members, $request);

        return $entity;
    }

    private function update(UpdateResourceOperation $operation): DataResponse|AcceptedResponse|ErrorResponse
    {
        $this->linkageGuard?->forget();
        $server = $this->server($operation->context());
        $type = $operation->target()->type;
        $id = $operation->target()->id;
        $body = $operation->body();
        $request = $this->jsonApiRequest($operation->context());

        $provider = $this->providers->forType($type);
        $entity = $id !== null ? $provider->fetchOne($type, $id) : null;
        if ($entity === null) {
            return ErrorResponse::fromException(new ResourceNotFound());
        }

        $persister = $this->persisters->forType($type);

        // Everything from the first before hook to the save runs in one transaction, so a
        // refusal or a failure after a hook flushed or the body's relationships were applied
        // leaves nothing behind. The write's typed meta, validated after the update gate,
        // comes back for the hooks that run after it.
        $written = new WrittenMeta();
        $entity = WriteTransaction::run($persister, $this->txContext, afterCommit: $this->afterCommit, beforeCommit: $this->beforeCommit, write: $this->withForeignKeyTransactions($server, $persister, $this->types->relationsFor($server, $type), function () use ($server, $persister, $type, $entity, $body, $request, &$written): object {
            return $this->updateWrite($server, $persister, $type, $entity, $body, $request, $written);
        }));
        $request = $written->on($request);
        // The write may have changed whether a related row is readable.
        $this->relationshipLinkage?->forgetReadDecisions();
        $this->readRouter?->forget();

        // The persister accepted the update for asynchronous processing — render a
        // `202 Accepted` pointing at the job resource, as the async create does; the
        // post-commit wiring and After* hooks below do not apply.
        if ($entity instanceof AcceptedForProcessing) {
            return $this->accepted($entity, $server, $type, OperationType::Update, $request);
        }

        $serializer = $server->serializerFor($type);

        // As for create: the PATCH response is the SAME DataResponse::fromResource VO,
        // so it honours the Relationship Queries profile and ?withCount identically —
        // window each rendered to-many relation to page 1 of its relatedQuery set and
        // install the ?withCount counts, mirroring the read arms. No-ops without the profile /
        // a ?withCount.
        $this->applyRelationshipWindows($server, $type, [$entity], $request);
        // A PATCH response honours ?include as a fetch does.
        $this->preloadIncludes([$entity], $type, $request, $server);
        $this->applyRelationshipCounts($server, $type, [$entity], $request);
        // Pivot relations render their meta.pivot as a fetch renders them.
        $serializer = $this->withPivotLinkage($server, $type, [$entity], $serializer, $request);

        $response = DataResponse::fromResource($entity, $serializer);

        // After-update then after-save hooks (post-commit) may replace the 200;
        // after-save fires last, so it has the final word. Deferred to post-commit
        // under an active Atomic Operations batch (replacement inert); fired inline
        // on the single-op path, unchanged.
        return $this->deferOrFire(function () use ($type, $request, $entity, $response): DataResponse {
            $afterUpdate = new AfterUpdateEvent($type, $request, $entity, $this->serverName($request));
            $this->dispatch($afterUpdate);
            $response = $afterUpdate->response() ?? $response;

            $afterSave = new AfterSaveEvent($type, $request, $entity, false, $this->serverName($request));
            $this->dispatch($afterSave);

            return $afterSave->response() ?? $response;
        }, $response);
    }

    /**
     * The update's write steps, run in its transaction: the update gate on the stored
     * resource, validation, the body's relationships, hydration, entity validation, the
     * before hooks and the persister's update. `$written` takes the write's typed meta.
     */
    private function updateWrite(Server $server, DataPersisterInterface $persister, string $type, object $entity, JsonApiRequestInterface $body, JsonApiRequestInterface $request, WrittenMeta &$written): object
    {
        // The update gate first judges the resource as stored: once the body is
        // applied, a caller could pass an ownership check by rewriting the owner.
        $this->dispatch(new BeforeApplyUpdateEvent($type, $request, $entity, $this->serverName($request)));

        // The meta is validated after the gate, as the attributes are, so a caller it
        // refuses learns nothing from a 422.
        $written = $this->writtenMeta($server, $type, $body, RequestMetaContext::forOperation(OperationType::Update, self::isAtomic($body)), OperationType::Update);
        $body = $written->on($body);
        $request = $written->on($request);

        // A shallow clone of the loaded target taken before hydration, so a
        // before-update hook can diff the incoming change against the prior state.
        $original = clone $entity;

        // The already-loaded target is passed to the validator so a PATCH
        // validates the MERGED resource state (stored values overlaid by the
        // incoming partial), not the partial alone — so a cross-field/conditional
        // rule that depends on a stored sibling absent from the body evaluates
        // correctly, and a required-on-update field present in stored state but
        // not re-sent does not spuriously 422.
        $this->windowBatcher?->check($server, $type, $request);
        ReadOnlyAttributeGuard::check($server, $this->types->resourceFor($server, $type), $body, creating: false);
        ReadOnlyRelationshipGuard::check($server, $this->types->resourceFor($server, $type), $body, creating: false);
        $this->validate($server, $type, $body, creating: false, existingObject: $entity);

        // As for create: replace the associations named in `data.relationships`
        // through the persister seam BEFORE core hydrates, so a flattened
        // `on()` attribute (hydrated AFTER relationships, reading its owner off the
        // parent) writes onto a related model switched in the SAME request body — not
        // the previously-associated owner. Relationships are still stripped
        // from the hydrate body, so core's hydrateRelationships() stays a no-op.
        $relationships = $this->extractRelationships($server, $type, $body, creating: false);

        // The parents the entity, and each member a to-many in the body adds or removes,
        // name as they were.
        $this->beforeCommit?->nameParentsOf($server, $type, $original, $request);
        $members = $this->changedBodyMembers($server, $type, $entity, $relationships, $request, creating: false);
        $this->nameParentsOfMembers($server, $members, $request);

        $entity = $this->applyRelationships($server, $persister, $type, $entity, $relationships, $body, $request, creating: false);

        // An `on()` attribute writes onto the target its relation's related endpoint
        // serves: scope the hops this body did not just set.
        if ($this->includeBatcher !== null) {
            $this->relationshipLinkage?->setIncluded(
                $this->includeBatcher->scopeEagerLoads($server, $type, $entity, $request, $this->bodyRelationshipNames($body)),
            );
        }

        $entity = $server->hydratorFor($type)->hydrate($this->datesForStorage($this->types->resourceFor($server, $type), $persister, $entity, $this->withoutRelationships($body)), $entity);
        \assert(\is_object($entity));
        $entity = $this->fillResourceMeta($server, $type, $entity, $body, creating: false);

        $this->validateEntity($server, $type, $entity, creating: false);

        // Each relationship the body set is checked against the changed resource too,
        // as at the relationship endpoint. These gates run before the hooks below, so a
        // refused caller never reaches one.
        foreach ($relationships as $relationship) {
            $this->dispatch(new BeforeRelationshipCommitEvent($type, $request, $entity, $relationship['relation'], $relationship['linkage'], Mode::Replace, $this->serverName($request)));
        }

        // Before-save then before-update hooks (the entity is mutable, `$original`
        // is the pre-change snapshot): a throw aborts before the persister commits. The
        // update gate judges the changed entity at BeforeSave, ahead of every hook.
        $this->dispatch(new BeforeSaveEvent($type, $request, $entity, false, $this->serverName($request)));
        $this->dispatch(new BeforeUpdateEvent($type, $request, $entity, $original, $this->serverName($request)));

        $entity = $persister->update($type, $this->unionsForStorage($this->types->resourceFor($server, $type), $persister, $entity, $body, creating: false));
        if (!$entity instanceof AcceptedForProcessing) {
            $this->writeDeferred($persister);
            // A child moved from one parent to another names both.
            $this->beforeCommit?->written($server, $type, $entity, $request, primary: true);
            $this->beforeCommit?->nameParentsOf($server, $type, $entity, $request);
            $this->nameParentsOfMembers($server, $members, $request);
        }

        return $entity;
    }

    /**
     * Renders a persister's async-accept marker ({@see AcceptedForProcessing}) as
     * core's `202` {@see AcceptedResponse}: the pollable job resource (through the job
     * type's registered serializer) or a meta-only status document, carrying the
     * `Content-Location` and any `Retry-After` the persister set. An async accept
     * cannot participate in an all-or-nothing Atomic Operations batch — it defers the
     * write past the batch's commit — so it is refused (`422`, rolling the batch back)
     * when a batch is in flight.
     */
    private function accepted(AcceptedForProcessing $accepted, Server $server, ?string $type = null, ?OperationType $operation = null, ?JsonApiRequestInterface $request = null): AcceptedResponse
    {
        if ($this->txContext?->isActive() ?? false) {
            throw new AsyncWriteNotAllowedInAtomicOperation();
        }

        $job = $accepted->job();
        $jobType = $accepted->jobType();

        $response = $job !== null && $jobType !== null
            ? AcceptedResponse::forResource($job, $server->serializerFor($jobType))
            : AcceptedResponse::fromMeta($accepted->meta());

        $response = $response->withContentLocation($accepted->contentLocation());

        $retryAfter = $accepted->retryAfter();
        if ($retryAfter !== null) {
            $response = $response->withRetryAfter($retryAfter);
        }

        // The job document's declared meta: the members a hook supplies from the job, beside
        // what the persister set, which wins.
        $meta = $type !== null && $operation !== null && $this->documentMeta !== null
            ? $this->documentMeta->forAccepted($server, $type, $operation)
            : null;
        if ($meta !== null && $request !== null && !$meta->isEmpty()) {
            $response = $response->withMeta($meta->fill($response->meta(), $response->job(), $request));
        }

        return $response;
    }

    /**
     * Collects the writable relationships present in the write body, each paired
     * with its parsed linkage, so the handler can apply them through the persister
     * seam after core hydrates the attributes. Each named relationship is resolved
     * through the dual-source {@see TypeMetadataResolver::relationNamed()} — a
     * resource's own relations or a resource-less type's standalone relations — so a type with
     * no resource can still have its relationships set on a
     * whole-resource write. A relationship that is unknown, or read-only for this
     * operation, is skipped — the read-only gate mirrors core's
     * `AbstractResource::hydrateRelationships()`, which never sees these because the
     * handler strips relationships from the body before core hydrates, so the gate
     * is reapplied here.
     *
     * @return list<array{relation: RelationInterface, linkage: ToOneRelationship|ToManyRelationship}>
     */
    private function extractRelationships(Server $server, string $type, JsonApiRequestInterface $body, bool $creating): array
    {
        $collected = [];
        foreach ($this->bodyRelationshipNames($body) as $name) {
            $relation = $this->types->relationNamed($server, $type, $name);
            if ($relation === null) {
                continue;
            }

            // Reapply core's read-only relationship gate: a relation the author marked
            // readOnly() must not be writable through a whole-resource body. The gate
            // is request-aware — a `readOnly(fn)` relation is writable
            // for a caller it is *not* read-only for — and consults the inbound
            // request, mirroring core's own request-aware `hydrateRelationships()`.
            if ($relation->isReadOnlyFor($creating, $body)) {
                continue;
            }

            if ($relation->isToMany()) {
                if ($body->hasToManyRelationship($name)) {
                    $collected[] = ['relation' => $relation, 'linkage' => $body->getToManyRelationship($name)];
                }

                continue;
            }

            if ($body->hasToOneRelationship($name)) {
                $collected[] = ['relation' => $relation, 'linkage' => $body->getToOneRelationship($name)];
            }
        }

        return $collected;
    }

    /**
     * Rejects a resource object whose `attributes`, `relationships` or `meta`, or one of
     * whose relationships, is present but not an object. The write path reads each of
     * them as a map and would otherwise skip one it can't read.
     *
     * @throws RequestBodyInvalidJsonApi
     */
    private function assertObjectMembers(JsonApiRequestInterface $body): void
    {
        $data = $body->getResource();
        if (!\is_array($data)) {
            return;
        }

        $violations = [];
        foreach (['attributes', 'relationships', 'meta'] as $member) {
            if (\array_key_exists($member, $data) && !\is_array($data[$member])) {
                $violations[] = ['message' => \sprintf('the "%s" member must be an object', $member), 'property' => '/data/' . $member];
            }
        }

        foreach (\is_array($data['relationships'] ?? null) ? $data['relationships'] : [] as $name => $relationship) {
            if (!\is_array($relationship)) {
                $violations[] = ['message' => \sprintf('the "%s" relationship must be an object', $name), 'property' => '/data/relationships/' . \str_replace(['~', '/'], ['~0', '~1'], (string) $name)];
            }
        }

        if ($violations !== []) {
            throw new RequestBodyInvalidJsonApi($violations);
        }
    }

    /**
     * Applies each collected relationship to the hydrated entity through the
     * persister's relationship seam in {@see Mode::Replace} — the persister resolves
     * the linkage ids to the related references/objects and sets the association —
     * deferring the commit (`$flush = false`) so the subsequent
     * {@see DataPersisterInterface::create()}/{@see DataPersisterInterface::update()}
     * owns the single flush and a not-yet-persisted create target is never flushed
     * mid-association.
     *
     * An embedded relationship in a whole-resource write is a FULL replacement of the
     * named association (never an incremental add/remove), so on an UPDATE each one is
     * gated by {@see guardMutability()} in {@see Mode::Replace} — the same gate the
     * dedicated `/relationships/{rel}` endpoint applies — before the persister runs, so
     * a `cannotReplace(fn)` relation embedded in a `PATCH` raises core's typed `403`
     * exactly as a `PATCH …/relationships/{rel}` would (an empty to-one linkage maps to
     * the `allowsRemove*` check inside the gate, so `Mode::Replace` is correct for both
     * cardinalities). The gate is **skipped on a CREATE**: the `cannot*` gates govern
     * mutation of an EXISTING relationship, but a create sets the initial state (there
     * is nothing to replace), and gating it would make a `cannotReplace` relation
     * impossible to ever set, since such a relation also has no relationship endpoint.
     *
     * A relation that declares `fillUsing()` is written by its hook rather than the
     * persister, exactly as core's own whole-resource hydration would, after the same
     * gates and scoped linkage resolution.
     *
     * @param list<array{relation: RelationInterface, linkage: ToOneRelationship|ToManyRelationship}> $relationships
     */
    private function applyRelationships(
        Server $server,
        DataPersisterInterface $persister,
        string $type,
        object $entity,
        array $relationships,
        JsonApiRequestInterface $body,
        JsonApiRequestInterface $request,
        bool $creating,
        bool $gated = false,
    ): object {
        foreach ($relationships as $relationship) {
            if ($creating === false) {
                $this->guardMutability(
                    $relationship['relation'],
                    $relationship['relation']->name(),
                    $relationship['linkage'],
                    Mode::Replace,
                    $body,
                    $entity,
                );
            }

            // A relation's own mutate gate applies here as on its relationship endpoint.
            if (!$gated) {
                $this->dispatch(new BeforeEmbeddedRelationshipWriteEvent(
                    $type,
                    $request,
                    $entity,
                    $relationship['relation'],
                    $relationship['linkage'],
                    $creating,
                    $this->serverName($request),
                ));
            }

            $linkage = $this->linkageGuard?->scope($server, $entity, $type, $relationship['relation'], $relationship['linkage'], Mode::Replace, $body, $creating)
                ?? $relationship['linkage'];
            if ($creating === false) {
                $this->guardMembership($server, $relationship['relation'], $linkage, Mode::Replace, $body, $entity, $type);
            }
            if (!$gated) {
                $this->guardMovedMembers($server, $persister, $type, $request, $entity, $relationship['relation'], $linkage, Mode::Replace, $relationship['linkage'], atEndpoint: false);
            }

            if ($this->fillsThroughHook($relationship['relation'])) {
                $entity = $this->fillRelationship($server, $persister, $relationship['relation'], $entity, $linkage, Mode::Replace, $body, endpoint: false);

                continue;
            }

            $this->mutateMembers($server, $persister, $type, $entity, $relationship['relation'], $linkage, Mode::Replace, $body, flush: false);
        }

        return $entity;
    }

    /**
     * The new model a create hydrates: built by the type's resource, or its standalone
     * hydrator, when it implements {@see InstantiatesEntityInterface}, otherwise by the
     * persister.
     */
    private function instantiate(Server $server, DataPersisterInterface $persister, string $type, JsonApiRequestInterface $request): object
    {
        $resource = $this->types->resourceFor($server, $type);
        $instantiates = $resource instanceof InstantiatesEntityInterface ? $resource : null;
        if ($instantiates === null && $resource === null && $server->hasHydratorFor($type)) {
            $hydrator = $server->hydratorFor($type);
            $instantiates = $hydrator instanceof InstantiatesEntityInterface ? $hydrator : null;
        }

        return $instantiates?->instantiate(new HookContext($request, $this->serverName($request), $type))
            ?? $persister->instantiate($type);
    }

    /**
     * Writes what a persister that defers relationship writes still holds. Its own
     * `update()` or `create()` normally has, but one that overrides them without writing the
     * held changes would otherwise drop them.
     */
    private function writeDeferred(DataPersisterInterface $persister): void
    {
        if ($persister instanceof DefersRelationshipWritesInterface) {
            $persister->writeDeferred();
        }
    }

    /**
     * Writes a relation's members through the persister. A `MorphToMany` declared with
     * `identifiedByRows()` and no `fillUsing()` writes its link rows from the plan core
     * computes, positions included, and any other relation declared with `positionedBy()` writes its
     * positions too, when the persister writes them.
     */
    private function mutateMembers(
        Server $server,
        DataPersisterInterface $persister,
        string $type,
        object $entity,
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        JsonApiRequestInterface $request,
        bool $flush,
    ): object {
        $factory = $linkage instanceof ToManyRelationship && $persister instanceof BuildsPivotRowsInterface
            ? $this->pivotRowFactory($server, $type, $relation, $linkage, $mode, $request)
            : null;
        if ($factory !== null) {
            \assert($persister instanceof BuildsPivotRowsInterface);

            return $persister->withPivotRowFactory($factory, fn(): object => $this->writeMembers($server, $persister, $type, $entity, $relation, $linkage, $mode, $request, $flush));
        }

        return $this->writeMembers($server, $persister, $type, $entity, $relation, $linkage, $mode, $request, $flush);
    }

    /**
     * The factory the type's {@see InstantiatesPivotInterface} gives the persister for
     * the new rows of a pivot `belongsToMany`, or null when the relation is not one or
     * the type declares no such hook. The hook lives on the resource, or on the
     * standalone hydrator of a type with none, as {@see instantiate()}'s does.
     *
     * @return (\Closure(object, object, array<string, mixed>): ?object)|null
     */
    private function pivotRowFactory(Server $server, string $type, RelationInterface $relation, ToManyRelationship $linkage, Mode $mode, JsonApiRequestInterface $request): ?\Closure
    {
        if (!$relation instanceof BelongsToMany || $relation->storedPivotFields() === []) {
            return null;
        }

        $resource = $this->types->resourceFor($server, $type);
        $hook = $resource instanceof InstantiatesPivotInterface ? $resource : null;
        if ($hook === null && $resource === null && $server->hasHydratorFor($type)) {
            $hydrator = $server->hydratorFor($type);
            $hook = $hydrator instanceof InstantiatesPivotInterface ? $hydrator : null;
        }
        if ($hook === null) {
            return null;
        }

        $context = new HookContext($request, $this->serverName($request), $type, $relation, $linkage, $mode);

        return static fn(object $parent, object $related, array $pivot): ?object => $hook->instantiatePivot($context, $parent, $related, $pivot);
    }

    private function writeMembers(
        Server $server,
        DataPersisterInterface $persister,
        string $type,
        object $entity,
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        JsonApiRequestInterface $request,
        bool $flush,
    ): object {
        // A foreign key is written on the related rows by their own persister. A persister that
        // defers relationship writes holds it: its own write flushes it, and one another
        // persister makes is handed over to run with the rest.
        if ($this->readRouter?->readsByForeignKey($relation) === true) {
            $plan = $this->foreignKeyPlan($server, $type, $entity, $relation, $linkage, $mode, $request);
            $holder = !$flush && $persister instanceof DefersRelationshipWritesInterface ? $persister : null;
            $write = static function (bool $flush) use ($plan, $relation, $type, $entity): void {
                if ($plan['writer'] instanceof WritesPolymorphicForeignKeysInterface && $plan['foreignKey']->morphColumns() !== null) {
                    $plan['writer']->writePolymorphicForeignKey($relation->relatedTypes()[0], $plan['foreignKey'], $type, $plan['parentKey'], $plan['attach'], $plan['detach'], $flush);
                } else {
                    $plan['writer']->writeForeignKey($relation->relatedTypes()[0], $plan['foreignKey'], $entity, $plan['parentKey'], $plan['attach'], $plan['detach'], $flush);
                }
            };
            match (true) {
                $holder === null => $write(true),
                $plan['writer'] === $holder => $write(false),
                default => $holder->defer(static fn() => $write(true)),
            };

            return $entity;
        }

        if ($relation instanceof MorphToMany && $relation->writesLinkRows() && $linkage instanceof ToManyRelationship && $persister instanceof WritesLinkRowsInterface) {
            return $persister->writeLinkRows($entity, $relation, $this->linkRowPlan($server, $type, $relation, $entity, $linkage, $mode, $request), $flush);
        }

        $column = $linkage instanceof ToManyRelationship ? $this->positionColumn($server, $relation) : null;
        if ($column !== null && $linkage instanceof ToManyRelationship && $persister instanceof WritesPositionsInterface) {
            return $persister->mutatePositioned($type, $entity, $relation, $linkage, $mode, $column, $flush);
        }

        return $persister->mutateRelationship($type, $entity, $relation, $linkage, $mode, $flush);
    }

    /**
     * Core's plan for writing `$linkage` to a declared `MorphToMany`'s link rows. A member
     * the parent links already keeps its storage key; a new one's wire id is decoded
     * through its type's id encoder. The members a guarded type's provider hides are
     * passed as hidden, and left out of the linkage the scope guard appended them to, so
     * core keeps them and orders them after the members the client sent.
     */
    private function linkRowPlan(Server $server, string $type, MorphToMany $relation, object $parent, ToManyRelationship $linkage, Mode $mode, JsonApiRequestInterface $request): LinkRowWritePlan
    {
        $current = $relation->identifiedMembers($parent, $request);
        $visible = $this->readRouter?->narrowed($server, $type, $relation, [$parent], new LinkRowQuery(fields: $relation->linkRowFields()), $request)[0];

        $keys = [];
        $hidden = [];
        // Pairs holding primary keys are matched with the linkage by the wire ids they
        // translate to, and a new member's wire id is translated to the key it stores.
        $byType = [];
        foreach ($current as $member) {
            $byType[$member->type][] = $member->id;
        }
        $maps = [];
        foreach ($byType as $memberType => $ids) {
            $maps[$memberType] = $this->readRouter?->storedWireIds($relation, $memberType, $ids);
        }
        foreach ($current as $member) {
            if (!$server->hasSerializerFor($member->type)) {
                continue;
            }

            $map = $maps[$member->type] ?? null;
            $wireKey = $member->type . "\0" . ($map !== null ? ($map[(string) $member->id] ?? throw RelatedReadRouter::dangling($type, $relation, $member->type, $member->id)) : RelatedReadRouter::wireId($server->serializerFor($member->type), $member->id));
            $keys[$wireKey] = $member->id;
            if ($visible !== null && !$visible->admits($member)) {
                $hidden[$wireKey] = [$member->type, $member->id];
            }
        }

        $sent = [];
        foreach ($linkage->resourceIdentifiers as $identifier) {
            if ($identifier->id !== null && !isset($keys[$identifier->type . "\0" . $identifier->id])) {
                $sent[$identifier->type][] = $identifier->id;
            }
        }
        $storedKeys = [];
        foreach ($sent as $memberType => $ids) {
            $storedKeys[$memberType] = $this->readRouter?->storedKeysOf($relation, $memberType, $ids);
        }

        $members = [];
        foreach ($linkage->resourceIdentifiers as $identifier) {
            if ($identifier->id === null || isset($hidden[$identifier->type . "\0" . $identifier->id])) {
                continue;
            }

            $key = $keys[$identifier->type . "\0" . $identifier->id]
                ?? (($storedKeys[$identifier->type] ?? null) !== null ? $storedKeys[$identifier->type][$identifier->id] ?? null : null)
                ?? $this->idEncoders?->encoderFor($identifier->type)?->decode($identifier->id)
                ?? $identifier->id;
            $pivot = [];
            foreach (\is_array($identifier->meta['pivot'] ?? null) ? $identifier->meta['pivot'] : [] as $field => $value) {
                $pivot[(string) $field] = $value;
            }
            $members[] = [$identifier->type, \is_int($key) ? $key : (\is_scalar($key) ? (string) $key : $identifier->id), $pivot];
        }

        return LinkRowWritePlan::for($relation, $parent, $mode, $members, $current, \array_values($hidden));
    }

    /**
     * The stored column a positioned to-many keeps each member's position in: its pivot
     * field's on a pivot relation, the related type's field's otherwise. `null` when the
     * relation isn't positioned.
     */
    private function positionColumn(Server $server, RelationInterface $relation): ?string
    {
        $position = $relation->isToMany() && $relation instanceof PositionedRelationInterface ? $relation->positionField() : null;
        if ($position === null) {
            return null;
        }

        $field = $relation instanceof PivotRelationInterface
            ? $relation->pivotField($position)
            : RelationSorts::relatedField($relation, $server, $position);

        return $field?->column() ?? $position;
    }

    /**
     * Whether `$relation` declares a `fillUsing()` hook, which then owns how the
     * relationship is written.
     */
    private function fillsThroughHook(RelationInterface $relation): bool
    {
        return RelationFillHook::declaredOn($relation);
    }

    /**
     * Writes `$linkage` through the relation's `fillUsing()` hook, the way core hydrates
     * it: a whole-resource write passes the linkage as core's own hydration does, and a
     * relationship endpoint passes a to-many's mode as core's `applyToMany()` does. The
     * hook may return a replacement model. An identified `MorphToMany` then has each
     * member's `meta.pivot` written onto the link row the hook left for it.
     */
    private function fillRelationship(
        Server $server,
        DataPersisterInterface $persister,
        RelationInterface $relation,
        object $entity,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        JsonApiRequestInterface $request,
        bool $endpoint,
    ): object {
        $linkRows = RelatedReadRouter::identifiesMembers($relation) && $linkage instanceof ToManyRelationship
            && ($relation->storedPivotFields() !== [] || ($relation->pivotAdditionalProperties()?->fills() ?? false))
            ? $relation
            : null;
        $before = $linkRows !== null ? LinkRowPivots::rows($linkRows, $entity, $server, $request) : [];
        $column = $linkRows !== null ? $this->positionColumn($server, $linkRows) : null;
        $current = $column !== null ? PositionTargets::current($before, $column) : [];

        $filled = $endpoint && $linkage instanceof ToManyRelationship
            ? $relation->applyToMany($entity, $linkage, $mode)
            : $relation->hydrateRelationship($entity, $linkage);
        $entity = \is_object($filled) ? $filled : $entity;
        $this->writtenRelations?->mark($entity, $relation->name());

        if ($linkRows !== null && $linkage instanceof ToManyRelationship) {
            LinkRowPivots::write($linkRows, $entity, $linkage, $mode, $before, $server, $request, $persister instanceof StoresDateTimesInterface ? $persister : null, $persister instanceof StoresDecimalsInterface ? $persister : null);

            // The hook decides which rows exist; their positions follow the linkage.
            if ($column !== null) {
                $rows = LinkRowPivots::rows($linkRows, $entity, $server, $request);
                $target = PositionTargets::for($mode, $current, LinkRowPivots::keys($linkage));
                $persister instanceof WritesPositionsInterface
                    ? $persister->writePositions($entity, $current, $target, $rows, $column, flush: false)
                    : PositionTargets::writeFinal($target, $rows, $column);
            }
        }

        return $entity;
    }

    /**
     * The members each to-many relationship of a create or update body adds or removes,
     * whose type names parents to check before commit.
     *
     * @param list<array{relation: RelationInterface, linkage: ToOneRelationship|ToManyRelationship}> $relationships
     *
     * @return list<array{0: string, 1: object}>
     */
    private function changedBodyMembers(Server $server, string $type, object $entity, array $relationships, JsonApiRequestInterface $request, bool $creating): array
    {
        $members = [];
        foreach ($relationships as $relationship) {
            \array_push($members, ...$this->changedMembers($server, $type, $entity, $relationship['relation'], $relationship['linkage'], Mode::Replace, $request, $creating));
        }

        return $members;
    }

    /**
     * The members a to-many write on `$parent` adds or removes, as `[type, member]` pairs,
     * when their type names parents to check before commit: the linked members an add adds
     * or a remove removes, and of a replacement the members it adds and the current ones it
     * drops. Nothing is read when no related type names parents. Only the changed members
     * are loaded, in the order the linkage, then the current members, list them.
     *
     * @return list<array{0: string, 1: object}>
     */
    private function changedMembers(Server $server, string $type, object $parent, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage, Mode $mode, JsonApiRequestInterface $request, bool $creating = false): array
    {
        if ($this->beforeCommit === null || !$linkage instanceof ToManyRelationship) {
            return [];
        }

        $naming = \array_values(\array_filter(
            $relation->relatedTypes(),
            fn(string $relatedType): bool => $this->types->resourceFor($server, $relatedType) instanceof NamesParentsToValidateInterface,
        ));
        if ($naming === []) {
            return [];
        }

        /** @var array<string, array{0: string, 1: string, 2: ?object}> $linked */
        $linked = [];
        foreach ($linkage->resourceIdentifiers as $identifier) {
            if ($identifier->id !== null) {
                $linked[$identifier->type . "\0" . $identifier->id] = [$identifier->type, $identifier->id, null];
            }
        }

        $current = [];
        if (!$creating) {
            if ($this->readRouter?->readsByForeignKey($relation) === true) {
                foreach ($this->foreignKeyMembers($server, $type, $parent, $relation, $request) as [$memberType, $id]) {
                    $current[$memberType . "\0" . $id] = [$memberType, $id, null];
                }
            } elseif (RelatedReadRouter::identifiesMembers($relation)) {
                // An identified relation's value is its link rows, so its members are its stored pairs.
                foreach (RelatedReadRouter::wirePairs($this->providers, $server, $type, $relation, $relation->storedIdentifierList($parent, $request)) as [$memberType, $id]) {
                    if ($server->hasSerializerFor($memberType)) {
                        $current[$memberType . "\0" . $id] = [$memberType, $id, null];
                    }
                }
            } else {
                $value = $relation->readValue($parent, $request);
                foreach (\is_iterable($value) ? $value : [] as $member) {
                    $serializer = \is_object($member) ? $relation->resolveSerializer($member, $server) : null;
                    if ($serializer === null || !\is_object($member)) {
                        continue;
                    }
                    $memberType = $serializer->getType($member);
                    $id = $serializer->getId($member);
                    $current[$memberType . "\0" . $id] = [$memberType, $id, $member];
                }
            }
        }

        $changed = match ($mode) {
            Mode::Add => \array_diff_key($linked, $current),
            Mode::Remove => \array_intersect_key($current, $linked),
            default => \array_diff_key($linked, $current) + \array_diff_key($current, $linked),
        };

        $toLoad = [];
        foreach ($changed as [$memberType, $id, $member]) {
            if ($member === null && \in_array($memberType, $naming, true)) {
                $toLoad[$memberType][] = $id;
            }
        }

        $loaded = [];
        foreach ($toLoad as $memberType => $ids) {
            $serializer = $server->serializerFor($memberType);
            foreach ($this->rowsById($memberType, $ids, $request) as $row) {
                $loaded[$memberType . "\0" . $serializer->getId($row)] = $row;
            }
        }

        $members = [];
        foreach ($changed as $key => [$memberType, , $member]) {
            $member ??= $loaded[$key] ?? null;
            if ($member !== null && \in_array($memberType, $naming, true)) {
                $members[] = [$memberType, $member];
            }
        }

        return $members;
    }

    /**
     * @param list<array{0: string, 1: object}> $members
     */
    private function nameParentsOfMembers(Server $server, array $members, JsonApiRequestInterface $request): void
    {
        foreach ($members as [$memberType, $member]) {
            $this->beforeCommit?->nameParentsOf($server, $memberType, $member, $request);
        }
    }

    /**
     * `$write` run inside a transaction on the persister of each related type a relation
     * among `$relations` writes through its foreign key, when that isn't `$persister`, so
     * the rows it writes commit or roll back with the parent's write.
     *
     * @template T
     *
     * @param iterable<RelationInterface> $relations
     * @param \Closure(): T               $write
     *
     * @return \Closure(): T
     */
    private function withForeignKeyTransactions(Server $server, DataPersisterInterface $persister, iterable $relations, \Closure $write): \Closure
    {
        $related = [];
        foreach ($relations as $relation) {
            $relatedType = $relation->relatedTypes()[0] ?? null;
            if ($relatedType === null || $this->readRouter?->readsByForeignKey($relation) !== true || !$this->persisters->supportsType($relatedType)) {
                continue;
            }

            $writer = $this->persisters->forType($relatedType);
            if ($writer !== $persister) {
                $related[\spl_object_id($writer)] = $writer;
            }
        }

        foreach ($related as $writer) {
            $inner = $write;
            $write = fn(): mixed => WriteTransaction::run($writer, $this->txContext, $inner);
        }

        return $write;
    }

    /**
     * The rows a write of `$linkage` moves through `$relation`'s foreign key: the linked
     * rows not yet members join the parent, and on a replace the members the linkage
     * leaves out, on a remove the linked members, leave it. The members are the ones the
     * relation's reads serve, so a row the related type's scope hides is never touched.
     * A leaving row whose foreign key storage can't clear refuses the write with the 403
     * of the mutation that drops it.
     *
     * @return array{writer: WritesForeignKeysInterface, foreignKey: ForeignKey, parentKey: mixed, attach: list<object>, detach: list<object>}
     *
     * @throws RemovalProhibited|FullReplacementProhibited when a leaving row's foreign key can't be cleared
     */
    private function foreignKeyPlan(Server $server, string $type, object $parent, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage, Mode $mode, JsonApiRequestInterface $request, bool $newParent = false): array
    {
        $relatedType = $relation->relatedTypes()[0] ?? '';
        $foreignKey = ForeignKey::of($relation, $server)
            ?? throw new \LogicException(\sprintf('Relation "%s" on resource type "%s" writes through the foreign key "%s", which is no stored field or to-one relation of type "%s".', $relation->name(), $type, (string) ForeignKey::nameOf($relation), $relatedType));
        $writer = $this->persisters->supportsType($relatedType) ? $this->persisters->forType($relatedType) : null;
        if ($foreignKey->morphColumns() !== null && !$writer instanceof WritesPolymorphicForeignKeysInterface) {
            throw new \LogicException(\sprintf(
                'Relation "%s" on resource type "%s" writes through the polymorphic foreign key "%s", but no persister serving type "%s" writes one. Implement %s on it.',
                $relation->name(),
                $type,
                $foreignKey->name,
                $relatedType,
                WritesPolymorphicForeignKeysInterface::class,
            ));
        }
        if (!$writer instanceof WritesForeignKeysInterface) {
            throw new \LogicException(\sprintf(
                'Relation "%s" on resource type "%s" writes through the foreign key "%s", but no persister serving type "%s" writes one. Implement %s on it.',
                $relation->name(),
                $type,
                $foreignKey->name,
                $relatedType,
                WritesForeignKeysInterface::class,
            ));
        }

        $relatedSerializer = $server->serializerFor($relatedType);
        $current = [];
        // A parent that is not stored yet holds no row.
        foreach ($newParent ? [] : $this->foreignKeyRows($server, $type, $parent, $relation, $request) as $row) {
            $current[$relatedSerializer->getId($row)] = $row;
        }

        $ids = [];
        $identifiers = $linkage instanceof ToManyRelationship ? $linkage->resourceIdentifiers : \array_filter([$linkage->resourceIdentifier]);
        foreach ($identifiers as $identifier) {
            if ($identifier->id !== null && $identifier->type === $relatedType) {
                $ids[$identifier->id] = $identifier->id;
            }
        }

        $attach = [];
        if ($mode !== Mode::Remove) {
            $missing = \array_values(\array_diff_key($ids, $current));
            foreach ($this->rowsById($relatedType, $missing, $request) as $row) {
                $attach[] = $row;
            }
        }

        $detach = $mode === Mode::Remove
            ? \array_values(\array_intersect_key($current, $ids))
            : ($mode === Mode::Replace ? \array_values(\array_diff_key($current, $ids)) : []);

        if ($detach !== [] && $writer->requiresForeignKey($relatedType, $foreignKey)) {
            throw $mode === Mode::Remove || ($linkage instanceof ToOneRelationship && $linkage->isEmpty())
                ? new RemovalProhibited($relation->name())
                : new FullReplacementProhibited($relation->name());
        }

        return [
            'writer' => $writer,
            'foreignKey' => $foreignKey,
            'parentKey' => ForeignKey::parentKey($server->serializerFor($type), $parent),
            'attach' => $attach,
            'detach' => $detach,
        ];
    }

    /**
     * The rows `$relation` reads through its foreign key for `$parent`, unpaged and
     * unfiltered, under the related type's scope.
     *
     * @return list<object>
     */
    private function foreignKeyRows(Server $server, string $type, object $parent, RelationInterface $relation, JsonApiRequestInterface $request): array
    {
        if ($this->readRouter === null) {
            return [];
        }

        $criteria = new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), request: $request);
        $items = $this->readRouter->foreignKeyPage($server, $type, $parent, $relation, $criteria, $request)->items;

        return \array_values(\array_filter(\is_array($items) ? $items : \iterator_to_array($items, false), \is_object(...)));
    }

    /**
     * `$relation`'s members through its foreign key, as `[type, wire id]` pairs.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function foreignKeyMembers(Server $server, string $type, object $parent, RelationInterface $relation, JsonApiRequestInterface $request): array
    {
        return $this->readRouter?->foreignKeyMembers($server, $type, $parent, $relation, $request) ?? [];
    }

    /**
     * The rows of `$type` among `$ids`, as its provider serves them.
     *
     * @param list<string> $ids
     *
     * @return list<object>
     */
    private function rowsById(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        if ($ids === [] || !$this->providers->supportsType($type)) {
            return [];
        }

        $provider = $this->providers->forType($type);
        if ($provider instanceof FetchesByIdsInterface) {
            return $provider->fetchByIds($type, $ids, $request);
        }

        return \array_values(\array_filter(\array_map(static fn(string $id): ?object => $provider->fetchOne($type, $id), $ids)));
    }

    /**
     * Each row a write through `$relation`'s foreign key points at `$parent` from another
     * parent, or from none, with the parent it leaves: its to-one target, or for a field
     * the row of `$type` its key names.
     *
     * @return list<array{member: object, from: ?object, fromType: ?string}>
     */
    private function foreignKeyMoves(Server $server, JsonApiRequestInterface $request, string $type, object $parent, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage, Mode $mode, bool $newParent = false): array
    {
        if ($mode === Mode::Remove) {
            return [];
        }

        $plan = $this->foreignKeyPlan($server, $type, $parent, $relation, $linkage, $mode, $request, $newParent);
        $foreignKey = $plan['foreignKey'];
        $morph = $foreignKey->morphColumns();
        $moves = [];
        foreach ($plan['attach'] as $row) {
            $fromType = $type;
            if ($morph !== null) {
                // The row's current owner is whatever its MorphTo pair names, of any type.
                $pair = $morph->pair($row);
                [$fromType, $from] = $pair ?? [$type, null];
            } else {
                $from = Accessor::get($row, $foreignKey->column);
            }
            // A field holds the parent's key, which may be a value object such as a Uuid;
            // only a to-one relation holds the parent itself.
            if ($from !== null && ($morph !== null || !$foreignKey->isRelation() || !\is_object($from))) {
                $encoder = $this->idEncoders?->encoderFor($fromType);
                $wireId = match (true) {
                    // A stored polymorphic id may be the storage key or the wire id.
                    $morph !== null && (\is_string($from) || \is_int($from)) => StoredIdForms::wireId($encoder, $from),
                    $encoder !== null => $encoder->encode($from),
                    default => \is_scalar($from) || $from instanceof \Stringable ? (string) $from : null,
                };
                $from = $wireId !== null && $this->providers->supportsType($fromType) ? $this->providers->forType($fromType)->fetchOne($fromType, $wireId) : null;
            }

            $moves[] = ['member' => $row, 'from' => \is_object($from) ? $from : null, 'fromType' => \is_object($from) ? $fromType : null];
        }

        return $moves;
    }

    /**
     * The member-move gate, for each member an add or replace would take from another
     * parent, or attach from none, when the relation is written through a foreign key or
     * the persister reports such moves. A member whose own to-one to its parent refuses
     * replacement refuses the write first ({@see MemberMoveProhibited}), naming every
     * such member at its place in `$sent`, the linkage as the client sent it. Then
     * {@see BeforeMemberMoveEvent} is dispatched for each, so the move can be authorized
     * and refused before the persister applies it.
     */
    private function guardMovedMembers(
        Server $server,
        DataPersisterInterface $persister,
        string $type,
        JsonApiRequestInterface $request,
        object $parent,
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        ToOneRelationship|ToManyRelationship $sent,
        bool $atEndpoint,
        bool $newParent = false,
    ): void {
        $moves = match (true) {
            // A fill hook writes the relation, so its foreign key is never planned or cleared.
            $this->readRouter?->readsByForeignKey($relation) === true && !$this->fillsThroughHook($relation) => $this->foreignKeyMoves($server, $request, $type, $parent, $relation, $linkage, $mode, $newParent),
            $linkage instanceof ToManyRelationship && $persister instanceof ReportsMovedMembersInterface => \array_map(
                static fn(MovedMember $moved): array => ['member' => $moved->member, 'from' => $moved->from, 'fromType' => $moved->from !== null ? $type : null],
                $persister->movedMembers($type, $parent, $relation, $linkage, $mode),
            ),
            $linkage instanceof ToOneRelationship && $persister instanceof ReportsMovedToOneMemberInterface => \array_map(
                static fn(MovedMember $moved): array => ['member' => $moved->member, 'from' => $moved->from, 'fromType' => $moved->from !== null ? $type : null],
                \array_values(\array_filter([$persister->movedToOneMember($type, $parent, $relation, $linkage)])),
            ),
            default => [],
        };
        if ($moves === []) {
            return;
        }

        $this->guardMemberMoveRule($server, $persister, $type, $request, $relation, $moves, $sent, $atEndpoint);

        foreach ($moves as $moved) {
            $this->dispatch(new BeforeMemberMoveEvent($type, $request, $parent, $relation, $moved['member'], $moved['from'], $this->serverName($request), $moved['fromType']));
        }
    }

    /**
     * Refuses the write when a member it would move may not change parent: the related
     * type's to-one back to the parent refuses replacement for the request and the member.
     *
     * @param list<array{member: object, from: ?object, fromType: ?string}> $moves
     *
     * @throws MemberMoveProhibited naming every such member
     */
    private function guardMemberMoveRule(Server $server, DataPersisterInterface $persister, string $type, JsonApiRequestInterface $request, RelationInterface $relation, array $moves, ToOneRelationship|ToManyRelationship $sent, bool $atEndpoint): void
    {
        $inverse = MemberMoveRule::inverseOf($server, $type, $relation, $persister);
        if ($inverse === null) {
            return;
        }

        $serializer = $server->serializerFor($relation->relatedTypes()[0] ?? '');
        $prohibited = [];
        foreach ($moves as $moved) {
            if (!$inverse->allowsReplaceFor($request, $moved['member'])) {
                $prohibited += MemberMoveRule::positionsOf($sent, $serializer->getId($moved['member']));
            }
        }
        if ($prohibited === []) {
            return;
        }

        \ksort($prohibited);
        $toMany = $sent instanceof ToManyRelationship;

        throw $atEndpoint
            ? MemberMoveProhibited::atRelationship($relation->name(), $prohibited, $toMany)
            : MemberMoveProhibited::inResource($relation->name(), $prohibited, $toMany);
    }

    /**
     * The relationship names present in the write body's `data.relationships`
     * member, or an empty list when the document carries none.
     *
     * @return list<string>
     */
    private function bodyRelationshipNames(JsonApiRequestInterface $body): array
    {
        $data = $body->getResource();
        if (!\is_array($data)) {
            return [];
        }

        $relationships = $data['relationships'] ?? null;
        if (!\is_array($relationships)) {
            return [];
        }

        /** @var list<string> $names */
        $names = \array_values(\array_filter(\array_keys($relationships), '\is_string'));

        return $names;
    }

    /**
     * A copy of the write body with `data.relationships` removed, so core's
     * per-type hydrator hydrates only the id + attributes and never assigns a
     * scalar linkage id to a typed association property — the bundle applies the
     * associations through the persister seam instead.
     */
    /**
     * The body with each `DateTime` attribute it sends put in the form the persister
     * stores, when the persister asks for one. Doctrine drops the offset of a naive
     * `datetime` column, so a value sent in `Z` arrives as the same instant in the zone
     * the column is stored in. Only attributes the request wrote are touched, and only
     * on a field documented as an RFC 3339 date-time, the shape the converted value is
     * written back in. A value not in that shape is left for core's cast to reject.
     */
    private function datesForStorage(?AbstractResource $resource, DataPersisterInterface $persister, object $entity, JsonApiRequestInterface $body): JsonApiRequestInterface
    {
        if ($resource === null || !$persister instanceof StoresDateTimesInterface) {
            return $body;
        }

        /** @var array<string, mixed> $document */
        $document = (array) $body->getParsedBody();
        $data = $document['data'] ?? null;
        $attributes = \is_array($data) ? ($data['attributes'] ?? null) : null;
        if (!\is_array($data) || !\is_array($attributes)) {
            return $body;
        }

        $changed = false;
        foreach ($resource->allFields() as $field) {
            if (!$field instanceof DateTime || $field instanceof Date || $field instanceof Time || $field->schemaFormat() !== 'date-time') {
                continue;
            }

            $value = $field->tryParseWire($attributes[$field->name()] ?? null);
            if ($value === null) {
                continue;
            }

            $stored = $persister->dateTimeForColumn($entity, $field->column() ?? $field->name(), $value);
            if (!$stored instanceof \DateTimeInterface || $stored->getTimezone()->getName() === $value->getTimezone()->getName()) {
                continue;
            }

            $attributes[$field->name()] = $stored->format('Y-m-d\\TH:i:s.uP');
            $changed = true;
        }

        if (!$changed) {
            return $body;
        }

        $data['attributes'] = $attributes;
        $document['data'] = $data;
        $converted = $body->withParsedBody($document);
        \assert($converted instanceof JsonApiRequestInterface);

        return $converted;
    }

    /**
     * Puts each top-level `Union` the request sent in core's stored form, when the
     * persister's column for it cannot hold a date-time object. A Doctrine `json` column
     * would encode a date member's `\DateTimeImmutable` as an object no member reads back.
     * It runs just before the persister writes, so validation and the before-write events
     * see the hydrated value.
     */
    private function unionsForStorage(?AbstractResource $resource, DataPersisterInterface $persister, object $entity, JsonApiRequestInterface $body, bool $creating): object
    {
        if ($resource === null || !$persister instanceof StoresDateTimesInterface) {
            return $entity;
        }

        $data = $body->getResource();
        $attributes = \is_array($data) ? ($data['attributes'] ?? null) : null;
        if (!\is_array($attributes)) {
            return $entity;
        }

        foreach ($resource->allFields() as $field) {
            if (!$field instanceof Union
                || !\array_key_exists($field->name(), $attributes)
                || $field->hydratesThroughHookFor($creating)
                || $field->relatedVia() !== null
                || $field->isHidden()
                || $field->isReadOnlyFor($creating, $body)) {
                continue;
            }

            $column = $field->column();
            if ($column === null || $persister->holdsDateTimes($entity, $column)) {
                continue;
            }

            $value = Accessor::get($entity, $column);
            if ($value === null) {
                continue;
            }

            $stored = Accessor::set($entity, $column, $field->toStoredForm($value));
            \assert(\is_object($stored));
            $entity = $stored;
        }

        return $entity;
    }

    private function withoutRelationships(JsonApiRequestInterface $body): JsonApiRequestInterface
    {
        /** @var array<string, mixed> $document */
        $document = (array) $body->getParsedBody();
        $data = $document['data'] ?? null;
        if (!\is_array($data) || !isset($data['relationships'])) {
            return $body;
        }

        unset($data['relationships']);
        $document['data'] = $data;

        $stripped = $body->withParsedBody($document);
        \assert($stripped instanceof JsonApiRequestInterface);

        return $stripped;
    }

    private function delete(DeleteResourceOperation $operation): DataResponse|MetaResponse|NoContentResponse|ErrorResponse
    {
        $type = $operation->target()->type;
        $id = $operation->target()->id;
        $request = $this->jsonApiRequest($operation->context());

        $entity = $id !== null ? $this->providers->forType($type)->fetchOne($type, $id) : null;
        if ($entity === null) {
            return ErrorResponse::fromException(new ResourceNotFound());
        }

        // A delete may carry a meta-only body, validated against what the type declares by
        // a BeforeDeleteEvent listener below the security gate, so a refused caller gets
        // its 403 first, and again here for a dispatcher without that listener.
        $server = $this->server($operation->context());
        $validatesMeta = fn(JsonApiRequestInterface $request): JsonApiRequestInterface => $this->writtenMeta($server, $type, $request, RequestMetaContext::forOperation(OperationType::Delete, self::isAtomic($request)))->on($request);

        // The before-delete gate (a throw aborts before the persister deletes — a
        // delete guard's natural seam, e.g. a 409 when the resource is referenced), then
        // the delete, in one transaction: a write the gate made is undone when the delete fails.
        $persister = $this->persisters->forType($type);
        $deletes = $this->types->resourceFor($server, $type);
        WriteTransaction::run($persister, $this->txContext, afterCommit: $this->afterCommit, beforeCommit: $this->beforeCommit, write: function () use ($server, $type, &$request, $entity, $persister, $deletes, $validatesMeta): void {
            $event = new BeforeDeleteEvent($type, $request, $entity, $this->serverName($request), $validatesMeta);
            $this->dispatch($event);
            $event->validateMeta();
            $request = $event->request;

            // The parents are named while the entity is still loaded.
            $this->beforeCommit?->nameParentsOf($server, $type, $entity, $request);

            if ($deletes instanceof DeletesEntityInterface) {
                $deletes->delete($entity, new HookContext($request, $this->serverName($request), $type, beforeCommit: $this->beforeCommit));
            } else {
                $persister->delete($type, $entity);
            }

            $this->beforeCommit?->deleted($entity);
        });

        // A type that declares a meta-only 200 and its members answers with them, else 204.
        $meta = $this->documentMeta?->forDelete($server, $this->contextServerName($operation->context()), $type);
        $response = $meta !== null && !$meta->isEmpty() ? MetaResponse::fromMeta([]) : NoContentResponse::create();

        // The after-delete hook (post-commit) may replace the response — e.g. a
        // soft-delete that renders the now-flagged resource instead. Deferred to
        // post-commit under an active Atomic Operations batch (replacement inert);
        // fired inline on the single-op path, unchanged.
        $response = $this->deferOrFire(function () use ($type, $request, $entity, $response): DataResponse|MetaResponse|NoContentResponse {
            $afterDelete = new AfterDeleteEvent($type, $request, $entity, $this->serverName($request));
            $this->dispatch($afterDelete);

            return $afterDelete->response() ?? $response;
        }, $response);

        return $response instanceof MetaResponse && $meta !== null ? $meta->applyTo($response, $request, $entity) : $response;
    }

    /**
     * Runs the Symfony Validator bridge over the request document, when one is
     * wired (it is optional — `symfony/validator` is a `suggest` dependency). A
     * bare serializer/hydrator pair declares no constraints, so there is nothing
     * to validate. On an update the already-loaded `$existingObject` is forwarded
     * so the bridge validates the MERGED resource state (stored values overlaid by
     * the incoming partial) rather than the partial alone; on create it
     * is null.
     */
    private function validate(Server $server, string $type, JsonApiRequestInterface $body, bool $creating, ?object $existingObject = null): void
    {
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        // On an update, read each pivot relation's existing rows so the validator can
        // fold them under the incoming linkage meta per member (an existing member
        // validates the merged pivot in the update context, a new member the incoming
        // meta in create context). On create there is no parent, so the map is empty —
        // every member is new.
        $existingPivots = $existingObject !== null
            ? $this->existingPivots($server, $type, $body, $existingObject)
            : [];

        if ($this->validator === null) {
            // Without symfony/validator only the constraint rules go unchecked.
            $this->wireTypes->validate($resource, $body, $creating, $existingPivots);

            return;
        }

        $this->validator->validate($resource, $body, $creating, $existingObject, $existingPivots);
    }

    /**
     * The existing pivot rows of each `belongsToMany` pivot relation present in the
     * write body, keyed by relation name then by related id — read through the read
     * provider's {@see DataProviderInterface::fetchRelationshipPivot()} seam off the
     * already-loaded parent. Only pivot relations carried in the body are read; a
     * non-pivot relation (or a provider that stores no pivot) returns `[]` and is
     * skipped. The validator uses this to validate an existing member's MERGED pivot in
     * the update context.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function existingPivots(Server $server, string $type, JsonApiRequestInterface $body, object $parent): array
    {
        $provider = $this->providers->forType($type);

        $existingPivots = [];
        foreach ($this->bodyRelationshipNames($body) as $name) {
            $relation = $this->types->relationNamed($server, $type, $name);
            if ($relation !== null && RelatedReadRouter::identifiesMembers($relation) && $relation->storedPivotFields() !== []) {
                $existingPivots[$name] = LinkRowPivots::stored($relation, $parent, $server, $body);

                continue;
            }
            // An inverse relation is never written, so its pivot is never merged.
            if (!$relation instanceof BelongsToMany || $relation->isInverse() || $relation->pivotFields() === []) {
                continue;
            }

            $pivot = $provider->fetchRelationshipPivot($type, $parent, $relation);
            if ($pivot !== [] && $this->linkageGuard !== null && $body->hasToManyRelationship($name)) {
                $pivot = $this->linkageGuard->visiblePivot($server, $relation, $pivot, $body->getToManyRelationship($name), $body);
            }
            if ($pivot !== []) {
                $existingPivots[$name] = $pivot;
            }
        }

        return $existingPivots;
    }

    /**
     * Format-validates a relationship-mutation endpoint's parsed linkage against the
     * related type's id format through the validator bridge, when one is wired (it is
     * optional). A no-op without the validator. The {@see Mode} and the relation's
     * existing pivot rows are forwarded so a pivot add/replace validates each member's
     * pivot `meta` in the per-member new/existing context — a member already in the
     * relationship merges its stored pivot row under the incoming meta and validates in
     * the update context (a writable field absent from meta keeps its stored value),
     * while a genuinely-new member validates the incoming meta in the create (new-row)
     * context (a required writable pivot field absent on it is a `422` before persist,
     * never a DB NOT-NULL `500`).
     *
     * @param ToOneRelationship|ToManyRelationship $linkage
     * @param array<string, array<string, mixed>>  $existingPivot the relation's existing pivot rows, by related id
     */
    private function validateLinkage(RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage, Mode $mode, array $existingPivot = []): void
    {
        if ($this->validator === null) {
            $this->wireTypes->validateRelationshipLinkage($relation, $linkage, $mode, $existingPivot);

            return;
        }

        $this->validator->validateRelationshipLinkage($relation, $linkage, $mode, $existingPivot);
    }

    /**
     * Runs the bridge's entity-level pass over the hydrated entity (uniqueness and
     * other {@see \haddowg\JsonApiBundle\Validation\EntityConstraintInterface} rules
     * that need the persisted object). A no-op without the optional validator, or
     * for a resource that declares no entity-level constraint.
     */
    private function validateEntity(Server $server, string $type, object $entity, bool $creating): void
    {
        if ($this->validator === null) {
            return;
        }

        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        $this->validator->validateEntity($resource, $entity, $creating);
    }

    private function server(OperationContext $context): Server
    {
        $server = $context->server;
        \assert($server instanceof Server);

        return $server;
    }

    /**
     * Dispatches a lifecycle event through the injected Symfony dispatcher — a
     * no-op when no dispatcher is wired (the events are an opt-in seam, off when
     * symfony/event-dispatcher is absent). A before-event subscriber that throws a
     * {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface} propagates out of
     * here to the route-scoped exception listener; an after-event subscriber's
     * replaced response is read back off the event by the caller.
     */
    private function dispatch(object $event): void
    {
        $this->dispatcher?->dispatch($event);
    }

    /**
     * Fires an After* lifecycle dispatch either inline (the single-op path) or
     * deferred to post-commit (an active Atomic Operations batch) — the ONLY
     * behavioural difference the batch makes to the write arms.
     *
     * On the single-op path the {@see WriteTransactionContext} is inactive (or
     * absent), so this runs `$fire` immediately and honours its response
     * replacement exactly as today — byte-for-byte unchanged behaviour.
     *
     * Under an active batch (exercised by the executor in the next slice) the
     * dispatch is enqueued to run after the batch's transaction commits, and the
     * pre-After* `$response` is returned unchanged: the After* response replacement
     * is intentionally inert under atomic, because the aggregate batch result is
     * authoritative. A rolled-back batch never drains the queue, so its hooks never
     * fire.
     *
     * @template TResponse of object
     *
     * @param callable(): TResponse $fire runs the After* dispatch and returns the
     *                                    (possibly replaced) response
     * @param TResponse             $response the pre-After* response, returned verbatim when deferred
     *
     * @return TResponse
     */
    private function deferOrFire(callable $fire, object $response): object
    {
        if ($this->txContext !== null && $this->txContext->isActive()) {
            $this->txContext->enqueuePostCommit(static function () use ($fire): void {
                $fire();
            });

            return $response;
        }

        return $fire();
    }

    /**
     * Whether `$type` exposes `$operation` on the request's server. Without the
     * descriptor registry (a programmatic wiring) every operation counts as exposed.
     */
    private function exposes(string $type, Operation $operation, JsonApiRequestInterface $request): bool
    {
        if ($this->descriptors === null) {
            return true;
        }

        $descriptor = $this->descriptors->forType($this->serverName($request), $type);

        return $descriptor !== null && \in_array($operation->value, $descriptor['operations'], true);
    }

    /**
     * Whether `$type` is a singleton on the request's server, served at `/{uriType}`
     * with no id.
     */
    private function isSingleton(string $type, JsonApiRequestInterface $request): bool
    {
        return ($this->descriptors?->forType($this->serverName($request), $type)['singleton'] ?? false) === true;
    }

    /**
     * The name of the server the request dispatched on, read from the
     * `_jsonapi_server` request attribute the {@see \haddowg\JsonApiBundle\EventListener\RequestListener}
     * carries through (the route default Symfony's PsrHttpFactory copies onto the
     * PSR request), defaulting to the implicit `default` server. It is passed on
     * each event so a subscriber can resolve the right server in a multi-server app.
     */
    private function serverName(JsonApiRequestInterface $request): string
    {
        $name = $request->getAttribute('_jsonapi_server');

        return \is_string($name) && $name !== '' ? $name : ServerProvider::DEFAULT_SERVER;
    }

    /**
     * The server an operation runs on: the request's, else, for a programmatic dispatch,
     * the one the context's server was built as (its bound relation authorizer knows),
     * else the implicit `default` server.
     */
    private function contextServerName(OperationContext $context): string
    {
        $request = $context->httpRequest();
        $name = $request?->getAttribute('_jsonapi_server');
        if (\is_string($name) && $name !== '') {
            return $name;
        }

        return ServerName::of($context->server);
    }
}
