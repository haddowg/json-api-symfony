<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Atomic;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApi\Atomic\AtomicLoopBackendInterface;
use haddowg\JsonApi\Atomic\AtomicOperationCode;
use haddowg\JsonApi\Atomic\AtomicResult;
use haddowg\JsonApi\Atomic\LocalIdRegistry;
use haddowg\JsonApi\Atomic\OperationDescriptor;
use haddowg\JsonApi\Atomic\Ref;
use haddowg\JsonApi\Exception\ResourceIdConflict;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\Operation\AddToRelationshipOperation;
use haddowg\JsonApi\Operation\CreateResourceOperation;
use haddowg\JsonApi\Operation\DeleteResourceOperation;
use haddowg\JsonApi\Operation\JsonApiOperationInterface;
use haddowg\JsonApi\Operation\OperationContext;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Operation\RemoveFromRelationshipOperation;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Operation\UpdateRelationshipOperation;
use haddowg\JsonApi\Operation\UpdateResourceOperation;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\WireNumbers;
use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApi\Response\NoContentResponse;
use haddowg\JsonApi\Scope\ScopeEnforcer;
use haddowg\JsonApi\Serializer\UriTypeAwareInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\DataPersister\AfterCommit;
use haddowg\JsonApiBundle\DataPersister\BeforeCommitValidation;
use haddowg\JsonApiBundle\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiBundle\DataPersister\TransactionalDataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\WriteTransactionContext;
use haddowg\JsonApiBundle\Operation\CrudOperationHandler;
use haddowg\JsonApiBundle\Operation\DocumentMetaResolver;
use haddowg\JsonApiBundle\Operation\Operation;
use haddowg\JsonApiBundle\Operation\RequestMetaResolver;
use haddowg\JsonApiBundle\Operation\SingletonIdResolver;
use haddowg\JsonApiBundle\Operation\TargetResolver;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use haddowg\JsonApiBundle\Server\RouteDescriptorRegistry;
use haddowg\JsonApiBundle\Server\ServerProvider;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;
use haddowg\JsonApiBundle\Validation\ObjectView;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;

/**
 * The bundle's Atomic Operations executor — the storage- and Symfony-specific
 * {@see AtomicLoopBackendInterface} the framework-agnostic {@see \haddowg\JsonApi\Atomic\AtomicLoop}
 * drives once per `POST /operations` batch.
 *
 * It turns each parsed {@see OperationDescriptor} into the matching core CRUD
 * operation VO and dispatches it through the bundle's own
 * {@see CrudOperationHandler} **in-process** — calling `handle()` directly, NOT
 * `Server::dispatch()`, so serving fires once for the whole batch (not per
 * sub-operation) and the per-op After* lifecycle hooks defer to post-commit via the
 * shared {@see WriteTransactionContext}. The whole batch runs inside one transaction
 * opened on every participating persister, committed together on success or rolled
 * back together on the first failure. It also holds one {@see AfterCommit} scope, so the
 * callbacks the operations register run once the batch commits and not before, and one
 * {@see BeforeCommitValidation} scope, whose checks run across the whole batch at the
 * start of {@see commit()}, before any persister commits.
 *
 * **Decoration is batch-scoped.** A handler decorator therefore wraps the batch as a
 * whole (it sees the single {@see \haddowg\JsonApi\Operation\AtomicOperationsOperation}),
 * NOT each sub-operation: the sub-operations re-enter the same handler instance this
 * backend was constructed with, bypassing any decorator chain. Per-sub-op decoration
 * is intentionally out of scope.
 *
 * **Local-id rewrite + registration.**
 *  - REWRITE (before dispatch): every `{type, lid}` the operation references — in its
 *    `ref` and in any linkage inside its `data` — is rewritten to `{type, id}` by
 *    resolving the `lid` through the shared {@see LocalIdRegistry}. A miss throws
 *    {@see \haddowg\JsonApi\Exception\LocalIdNotFound}, which the loop pointer-prefixes
 *    with the operation index and renders as the rolled-back error.
 *  - REGISTER (after an add): an `add` of a resource whose `data` carried a `lid`
 *    registers `(type, lid) → assigned-id` after the sub-operation creates the
 *    resource, so a later operation can reference it. A duplicate `(type, lid)` throws
 *    {@see \haddowg\JsonApi\Exception\LocalIdConflict}.
 *
 * **Pre-flight.** Before opening anything ({@see begin()}), every participating type's
 * persister is resolved and must implement {@see TransactionalDataPersisterInterface};
 * if any does not, the batch is refused with {@see AtomicOperationsNotSupported}
 * (`4xx`) before a single write — so a partial, non-rolled-back batch can never occur.
 *
 * **Result rendering.** A sub-operation's {@see DataResponse} is rendered to its
 * `{data?, meta?}` fragment (the result-object members the extension allows — never
 * `links`/`included`); a {@see NoContentResponse} (a delete, or a relationship/whole
 * update with nothing to return) is the empty result object.
 */
final class AtomicLoopBackend implements AtomicLoopBackendInterface
{
    /**
     * The participating transactional persisters, keyed by their object hash so the
     * same persister (e.g. the one Doctrine fallback shared across every entity type)
     * is begun / committed / rolled back exactly once.
     *
     * @var array<string, TransactionalDataPersisterInterface>
     */
    private array $transactional;

    /**
     * Whether {@see begin()} has actually opened the transactions, so a guarded
     * {@see rollback()} (e.g. a commit-failure rollback, or an executeOne throw before
     * begin completed) never double-rolls-back or rolls back a never-opened batch.
     */
    private bool $opened = false;

    /**
     * Whether the batch's {@see AfterCommit} scope is open, so it is closed exactly once.
     */
    private bool $scoped = false;

    /**
     * Whether the batch's {@see BeforeCommitValidation} scope is open, so it is closed exactly once.
     */
    private bool $validates = false;

    private readonly LoggerInterface $logger;

    /**
     * The batch's operations decoded with JSON objects kept as objects, decoded once on
     * first use.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $objectOperations = null;

    /**
     * The target each `href`-addressed operation resolves to, keyed by operation index.
     *
     * @var array<int, Target>
     */
    private array $hrefTargets = [];

    /**
     * The caller's id for each singleton type an `href` addresses, resolved once per batch.
     *
     * @var array<string, Target>
     */
    private array $singletonTargets = [];

    private readonly SingletonIdResolver $singletons;

    /**
     * @param list<OperationDescriptor> $descriptors the parsed batch, in request order
     * @param Server                    $server      the resolved server the batch dispatched on
     * @param JsonApiRequestInterface   $request     the batch request, the synthetic per-op requests are derived from
     * @param ?LoggerInterface          $logger      logs a post-commit hook that throws after the batch committed (best-effort; defaults to {@see NullLogger})
     */
    public function __construct(
        private readonly array $descriptors,
        private readonly Server $server,
        private readonly JsonApiRequestInterface $request,
        private readonly CrudOperationHandler $handler,
        private readonly DataPersisterRegistry $persisters,
        private readonly WriteTransactionContext $context,
        private readonly RouterInterface $router,
        private readonly TypeMetadataResolver $types,
        ?LoggerInterface $logger = null,
        // The per-server operation allow-lists; null in a programmatic wiring, where
        // every registered type and operation is writable.
        private readonly ?RouteDescriptorRegistry $routeDescriptors = null,
        // Holds the callbacks the batch's writes register until the batch commits.
        private readonly ?AfterCommit $afterCommit = null,
        // Resolves the caller's id for an href addressing a singleton type.
        ?SingletonIdResolver $singletons = null,
        // Set in debug mode only: checks each result's meta against its declaration.
        private readonly ?DocumentMetaResolver $documentMeta = null,
        // Collects the entities the batch checks before it commits.
        private readonly ?BeforeCommitValidation $beforeCommit = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->singletons = $singletons ?? new SingletonIdResolver();

        // Every href is resolved and shape-checked up front, so a bad one is refused with a
        // pointer to it before anything is written.
        foreach ($this->descriptors as $descriptor) {
            if ($descriptor->href !== null) {
                $this->hrefTargets[$descriptor->index] = $this->targetFromHref($descriptor);
            }
        }

        // Before the scope check, which has no scopes to resolve for a type the server lacks.
        $this->refuseUnknownTypes();

        // Scope pre-flight: every operation is checked against the batch request's grant
        // before begin() opens anything, so a refused batch writes nothing.
        ScopeEnforcer::forServer($this->server)?->enforceBatch($this->request, $this->batchOperations());

        // Pre-flight: resolve every participating type's persister up front and refuse
        // the batch if ANY is not transactional — before begin() opens anything.
        $this->transactional = $this->collectTransactionalPersisters();
    }

    public function begin(): void
    {
        // Open EVERY participating transaction FIRST — before activating the
        // deferred-hook context. Core's AtomicLoop::run() calls begin() OUTSIDE its
        // try/catch, so a persister's beginTransaction() that throws here would
        // otherwise leave the context active and an earlier transaction open, relying
        // solely on kernel.reset to clean up. Instead, if any begin throws, roll back
        // the ones already opened and rethrow — so a begin failure leaves nothing open
        // and the context inactive (defense-in-depth alongside the kernel.reset).
        $opened = [];
        try {
            foreach ($this->transactional as $hash => $persister) {
                $persister->beginTransaction();
                $opened[$hash] = $persister;
            }
        } catch (\Throwable $throwable) {
            foreach ($opened as $persister) {
                // A persister's own rollback() is a safe no-op when already closed.
                $persister->rollback();
            }

            throw $throwable;
        }

        // Every transaction is open: activate the context so each sub-operation's
        // After* dispatch is enqueued (not fired) for the life of the batch, and mark
        // the batch opened so a later rollback() unwinds it.
        $this->context->activate();
        $this->opened = true;

        // One scope for the whole batch: each operation's own scope nests inside it, so
        // nothing registered during the batch runs before the batch commits.
        $this->afterCommit?->open();
        $this->scoped = $this->afterCommit !== null;

        // Each operation's own scope nests inside it too, so the checks wait for the batch.
        $this->beforeCommit?->open($this->request, $this->server, batch: true);
        $this->validates = $this->beforeCommit !== null;
    }

    public function executeOne(OperationDescriptor $op, LocalIdRegistry $lids): AtomicResult
    {
        // (a) rewrite the `{type, lid}` the operation's `ref` references to `{type, id}`
        // via the shared registry — a miss throws LocalIdNotFound, which the loop
        // pointer-prefixes with this operation's index. (The `data` lids are rewritten in
        // (b'), once the target's relationship-ness is known.)
        $ref = $op->ref !== null ? $this->resolveRefLid($op->ref, $lids) : null;

        // (b) resolve the target — from ref (type[/id][/relationship]), by matching the
        // href against the router, or — for a resource `add` carrying neither — from the
        // resource object's own `data.type` (the create's only target source). The
        // `data.type` of a create is never a lid, so resolving the target from the raw
        // `data` (before its lids are rewritten) is safe.
        $target = match (true) {
            $ref !== null => $this->targetFromRef($ref),
            $op->href !== null => $this->resolveSingleton($this->hrefTargets[$op->index] ?? $this->targetFromHref($op)),
            default => new Target($this->createTypeFromData($op->data)),
        };

        // (b') rewrite every `{type, lid}` the operation's `data` references. WHICH lids
        // are references depends on the target: a relationship endpoint's `data` IS
        // linkage (a bare identifier, or a list of them), so its own `{type, lid}` is a
        // reference to resolve; a resource endpoint's `data` is a resource object, so only
        // the linkage inside its `relationships[*]` is a reference — the resource object's
        // OWN top-level `lid` (the create's local id) is NEVER resolved here (it is
        // registered after the add). This distinction cannot be made from `data`'s shape
        // alone — an attribute-less resource object `{type, lid}` is indistinguishable from
        // a bare identifier — so the target drives it.
        $data = $this->resolveDataLids($op->data, $target->hasRelationship(), $lids);

        // An update's resource object names an existing resource, so its own `lid` refers
        // to one an earlier operation created, and it hydrates with the id that resolves to.
        if ($op->opCode === AtomicOperationCode::Update && !$target->hasRelationship()) {
            $data = $this->resolveIdentifierLid($data, $lids);
        }

        $this->guardExposed($op->opCode, $target);

        // (c)/(d) build the matching core CRUD operation VO off a synthetic per-op
        // request carrying `{data: …}`, and dispatch it through the handler's own per-op
        // CRUD arms IN-PROCESS (handle(), never Server::dispatch — serving already fired
        // once for the batch).
        $operation = WireNumbers::operation($this->buildOperation($op->opCode, $target, $data, $op->index, $op->meta), $this->server, atomic: true);
        $this->beforeCommit?->atOperation($op->index, $op->opCode === AtomicOperationCode::Add && !$target->hasRelationship() && \is_array($data) && \is_string($data['lid'] ?? null) ? $data['lid'] : null);
        $response = $this->handler->handle($operation);

        // A sub-operation that resolved to a 404/400 (a missing update/delete target, an
        // unknown relationship) returns an ErrorResponse rather than throwing; surface it
        // as the throw the loop expects so the whole batch rolls back at this index.
        if ($response instanceof \haddowg\JsonApi\Response\ErrorResponse) {
            throw new SubOperationFailed($response, $this->server, $this->request);
        }

        // (f) a NoContentResponse (a delete, or an update with nothing to return) is the
        // empty result object; everything else renders to its `{data?, meta?}` fragment ONCE
        // (reused for both the lid registration below and the result).
        if ($response instanceof NoContentResponse) {
            return AtomicResult::empty();
        }
        $fragment = $this->fragmentOf($response, $operation);

        // (e) after an add that created a resource, register (type, lid) → assigned id so
        // a later operation can reference it (a duplicate (type, lid) throws LocalIdConflict).
        if ($op->opCode === AtomicOperationCode::Add) {
            $this->registerCreatedLid($target->type, $data, $fragment, $lids);
        }

        return AtomicResult::fromDocument($fragment);
    }

    public function commit(): void
    {
        // Every operation has run: check what the batch changed before anything commits. A
        // failure leaves the transactions open for the loop's rollback().
        if ($this->validates) {
            $this->beforeCommit?->validate();
        }

        // Commit each participating persister in turn. With a SINGLE persister (the default
        // — one shared Doctrine EntityManager, or the in-memory store) this is genuinely
        // atomic. With MULTIPLE distinct persisters there is no two-phase commit across
        // them, so a later commit can fail after an earlier one has already made its writes
        // durable. We cannot undo a committed persister, but we MUST still roll back the
        // ones that have NOT yet committed — otherwise their open transactions would leak —
        // and re-raise the failure so the loop renders the batch as failed. The cross-store
        // in-memory witness is unaffected: its commit() (discardSnapshot) cannot fail, so
        // its multi-store batches stay all-or-nothing.
        $committed = [];
        try {
            foreach ($this->transactional as $hash => $persister) {
                $persister->commit();
                $committed[$hash] = true;
            }
        } catch (\Throwable $throwable) {
            foreach ($this->transactional as $hash => $persister) {
                if (!isset($committed[$hash])) {
                    // A persister's own rollback() is a safe no-op when already closed.
                    $persister->rollback();
                }
            }

            throw $throwable;
        }

        if ($this->validates) {
            $this->validates = false;
            $this->beforeCommit?->close();
        }

        // The data is durable: run the callbacks the batch's writes registered, then
        // drain the deferred After* hooks (FIFO). The batch has ALREADY committed, so a
        // hook that throws must NOT turn a successful, durably committed batch into a failure (and there is nothing to roll back — the data
        // stands). Each hook exception is therefore caught + LOGGED and the remaining
        // hooks still run; the batch's response is unaffected. The context is ALWAYS
        // deactivated, even if a hook threw, so it never stays active for the next
        // request (a finally belt alongside kernel.reset).
        try {
            if ($this->scoped) {
                $this->scoped = false;
                $this->afterCommit?->commit();
            }

            $this->context->drain(function (\Throwable $throwable): void {
                $this->logger->error(
                    'A deferred After* lifecycle hook threw after an Atomic Operations batch committed; '
                    . 'the batch already succeeded, so the error is logged and ignored.',
                    ['exception' => $throwable],
                );
            });
        } finally {
            $this->context->deactivate();
        }
    }

    public function rollback(): void
    {
        // Guarded: roll back only the transactions begin() actually opened (a pre-begin
        // executeOne failure, or a never-opened batch, leaves nothing to undo), and each
        // persister's own rollback() is itself a safe no-op when already closed / inactive
        //, so a commit-failure rollback never throws a secondary
        // error that masks the original.
        if ($this->opened) {
            foreach ($this->transactional as $persister) {
                $persister->rollback();
            }
            $this->opened = false;
        }

        // ALWAYS discard the deferred queue and deactivate, even when nothing was opened —
        // a rolled-back batch fires no After* hooks, and the context must never stay active.
        $this->context->deactivate();

        // Nor does it run the callbacks its writes registered.
        if ($this->scoped) {
            $this->scoped = false;
            $this->afterCommit?->discard();
        }

        if ($this->validates) {
            $this->validates = false;
            $this->beforeCommit?->close();
        }
    }

    /**
     * Refuses the whole batch when a participating type has no registered persister, or
     * is not registered on the batch's server: a client error ({@see AtomicTargetTypeUnknown},
     * `404`), mirroring the routing miss a direct CRUD call would hit (there is no routing
     * step inside a batch).
     *
     * @throws AtomicTargetTypeUnknown
     */
    private function refuseUnknownTypes(): void
    {
        foreach ($this->participatingTypes() as $type) {
            // A type registered only on another server is unknown to this batch.
            if (!$this->persisters->supportsType($type) || ($this->routeDescriptors !== null && $this->descriptor($type) === null)) {
                throw new AtomicTargetTypeUnknown($type);
            }
        }
    }

    /**
     * Resolves the persister of every participating type and returns the transactional
     * ones, keyed by object hash (so one shared persister begins/commits/rolls back
     * once). Every type is known by now ({@see refuseUnknownTypes()}). The pre-flight
     * scan refuses the whole batch up front when a participating type's persister is NOT
     * a {@see TransactionalDataPersisterInterface}, or its resource is declared
     * `atomic: false` ({@see AtomicOperationsNotSupported}, through
     * {@see AtomicParticipation}, which the OpenAPI metadata reads too).
     *
     * Multiple DISTINCT transactional persisters are tolerated (a batch may span types
     * backed by separate stores), but the all-or-nothing guarantee then rests on
     * {@see commit()} being able to undo the not-yet-committed persisters when a later
     * commit fails — see {@see commit()} for the cross-persister-commit boundary.
     *
     * @return array<string, TransactionalDataPersisterInterface>
     *
     * @throws AtomicOperationsNotSupported
     */
    private function collectTransactionalPersisters(): array
    {
        $transactional = [];
        foreach ($this->participatingTypes() as $type) {
            $persister = $this->persisters->forType($type);
            $refusal = AtomicParticipation::refusal($type, $persister, $this->descriptor($type));
            if ($refusal !== null) {
                throw $refusal;
            }
            \assert($persister instanceof TransactionalDataPersisterInterface);

            $transactional[\spl_object_hash($persister)] = $persister;

            // A relation written through a foreign key writes its related type's rows, so a
            // transactional persister of that type joins the batch too.
            foreach ($this->types->relationsFor($this->server, $type) as $relation) {
                $relatedType = $relation->relatedTypes()[0] ?? null;
                if ($relatedType === null || ForeignKey::nameOf($relation) === null || !$this->persisters->supportsType($relatedType)) {
                    continue;
                }

                $related = $this->persisters->forType($relatedType);
                if ($related instanceof TransactionalDataPersisterInterface) {
                    $transactional[\spl_object_hash($related)] = $related;
                }
            }
        }

        return $transactional;
    }

    /**
     * Refuses an operation whose target type does not expose the matching write on
     * this server: Create for an `add`, Update for an `update`, Delete for a `remove`,
     * and Update for any relationship operation (it updates the parent).
     *
     * @throws AtomicOperationNotExposed
     */
    private function guardExposed(AtomicOperationCode $opCode, Target $target): void
    {
        if ($this->routeDescriptors === null) {
            return;
        }

        // A relationship operation updates its parent.
        $crud = OperationKey::forAtomicOperation($opCode, $target->relationship)->kind->operationType() ?? OperationType::Update;
        $operation = Operation::from($crud->value);

        if (!\in_array($operation->value, $this->descriptor($target->type)['operations'] ?? [], true)) {
            throw new AtomicOperationNotExposed($target->type, $operation);
        }
    }

    /**
     * Each batch entry's index, the type it writes and the operation it performs, read
     * from its `ref`, `href` or resource object before any local id is resolved.
     *
     * @return \Generator<int, array{string, OperationKey}>
     */
    private function batchOperations(): \Generator
    {
        foreach ($this->descriptors as $descriptor) {
            $target = match (true) {
                $descriptor->ref !== null => $this->targetFromRef($descriptor->ref),
                $descriptor->href !== null => $this->hrefTargets[$descriptor->index],
                default => new Target($this->createTypeFromData($descriptor->data)),
            };

            yield $descriptor->index => [$target->type, OperationKey::forAtomicOperation($descriptor->opCode, $target->relationship)];
        }
    }

    /**
     * The route descriptor of `$type` on the batch's server, or null when the type is
     * not registered there.
     *
     * @return array{operations: list<string>, ...}|null
     */
    private function descriptor(string $type): ?array
    {
        $server = $this->request->getAttribute('_jsonapi_server');
        $server = \is_string($server) && $server !== '' ? $server : ServerProvider::DEFAULT_SERVER;

        return $this->routeDescriptors?->forType($server, $type);
    }

    /**
     * The distinct primary types the batch writes to, resolved from each operation's
     * target (a `ref` carries its `type` directly; an `href` is matched against the
     * router to read its `_jsonapi_type` route default). A `ref` carrying only a `lid`
     * still names its `type`, so the type is known pre-flight without resolving the lid.
     *
     * @return list<string>
     */
    private function participatingTypes(): array
    {
        $types = [];
        foreach ($this->descriptors as $descriptor) {
            $type = match (true) {
                $descriptor->ref !== null => $descriptor->ref->type,
                $descriptor->href !== null => $this->hrefTargets[$descriptor->index]->type,
                // A resource `add` carrying neither ref nor href: its target is its
                // own `data.type` (the parser guarantees only an `add` may omit both).
                default => $this->createTypeFromData($descriptor->data),
            };

            $types[$type] = true;
        }

        return \array_keys($types);
    }

    /**
     * The `data.type` of a resource `add` that targets its endpoint neither by `ref`
     * nor `href` — the create's only target source. An add whose `data` carries no
     * string `type` is malformed; that is the parser's job, but a defensive
     * {@see AtomicHrefUnresolvable}-style guard keeps the executor total.
     */
    private function createTypeFromData(mixed $data): string
    {
        if (\is_array($data) && isset($data['type']) && \is_string($data['type']) && $data['type'] !== '') {
            return $data['type'];
        }

        throw new \haddowg\JsonApi\Exception\AtomicOperationsInvalid(
            "An atomic 'add' with no 'ref'/'href' must carry a resource object with a 'type'.",
            '',
        );
    }

    /**
     * Builds the core CRUD operation VO for the descriptor's code and resolved target,
     * carrying a synthetic per-operation {@see JsonApiRequestInterface} whose parsed
     * body is `{data: <data>}` (lids already rewritten). The relationship-vs-resource
     * distinction rides the target's relationship name:
     *  - `add`    → {@see CreateResourceOperation} | {@see AddToRelationshipOperation};
     *  - `update` → {@see UpdateResourceOperation}  | {@see UpdateRelationshipOperation};
     *  - `remove` → {@see DeleteResourceOperation}  | {@see RemoveFromRelationshipOperation}.
     */
    private function buildOperation(AtomicOperationCode $opCode, Target $target, mixed $data, int $index, mixed $meta = null): JsonApiOperationInterface
    {
        $query = new QueryParameters([], [], [], [], []);

        if ($target->hasRelationship()) {
            // A relationship operation's verb: replace = PATCH, add = POST, remove = DELETE.
            $method = match ($opCode) {
                AtomicOperationCode::Add => 'POST',
                AtomicOperationCode::Update => 'PATCH',
                AtomicOperationCode::Remove => 'DELETE',
            };
            $body = $this->subRequest($target, $method, $data, $index, $meta);
            $context = new OperationContext($this->server, $body);

            return match ($opCode) {
                AtomicOperationCode::Add => new AddToRelationshipOperation($target, $query, $context, $body),
                AtomicOperationCode::Update => new UpdateRelationshipOperation($target, $query, $context, $body),
                AtomicOperationCode::Remove => new RemoveFromRelationshipOperation($target, $query, $context, $body),
            };
        }

        // A resource operation's verb: add = POST (create), update = PATCH, remove = DELETE.
        // The verb is load-bearing — core's create path rejects a client-supplied `data.id`
        // (CLIENT_GENERATED_ID_NOT_SUPPORTED), so an update MUST be PATCH so the id is read
        // as the target, not a client-generated create id.
        $method = match ($opCode) {
            AtomicOperationCode::Add => 'POST',
            AtomicOperationCode::Update => 'PATCH',
            AtomicOperationCode::Remove => 'DELETE',
        };

        // An update's resource object names the resource it updates, as a PATCH body
        // does, so an id other than the target's is the same 409 a direct PATCH answers.
        $bodyId = \is_array($data) ? ($data['id'] ?? null) : null;
        if ($opCode === AtomicOperationCode::Update && \is_string($bodyId) && $bodyId !== '' && $target->id !== null && $bodyId !== $target->id) {
            throw new ResourceIdConflict($bodyId, $target->id);
        }

        $body = $this->subRequest($target, $method, $data, $index, $meta);
        $context = new OperationContext($this->server, $body);

        return match ($opCode) {
            AtomicOperationCode::Add => new CreateResourceOperation($target, $query, $context, $body),
            AtomicOperationCode::Update => new UpdateResourceOperation($target, $query, $context, $body),
            AtomicOperationCode::Remove => new DeleteResourceOperation($target, $query, $context),
        };
    }

    /**
     * A synthetic per-operation request derived from the batch request: the same
     * headers/attributes (so `_jsonapi_server` resolves and the handler's request-aware
     * predicates see the same caller) with the method + URI rewritten to the
     * sub-operation's verb/path and a parsed body of `{data: <data>}`. The verb is
     * load-bearing for the create-vs-update client-id rule (an update is PATCH so its
     * `data.id` is the target, not a rejected client-generated create id).
     *
     * The raw body stays the whole batch, so the operation's object-decoded `data`
     * rides an attribute for value validation ({@see ObjectView}).
     */
    private function subRequest(Target $target, string $method, mixed $data, int $index, mixed $meta = null): JsonApiRequestInterface
    {
        $uri = $this->request->getUri()->withPath($this->pathFor($target));

        // The operation's own `meta` is the sub-request's top-level `meta`, validated against
        // what its target declares for an atomic operation.
        $request = $this->request
            ->withMethod($method)
            ->withUri($uri, preserveHost: true)
            ->withParsedBody($meta === null ? ['data' => $data] : ['data' => $data, 'meta' => $meta])
            ->withAttribute(ObjectView::DATA_ATTRIBUTE, $this->objectDataOf($index))
            ->withAttribute(RequestMetaResolver::ATOMIC_ATTRIBUTE, true);
        \assert($request instanceof JsonApiRequestInterface);

        return $request;
    }

    /**
     * The `data` member of the batch's operation at `$index`, decoded with JSON objects
     * kept as objects; `null` when the batch body offers none.
     */
    private function objectDataOf(int $index): mixed
    {
        if ($this->objectOperations === null) {
            $document = ObjectView::decode((string) $this->request->getBody());
            $operations = $document instanceof \stdClass ? ($document->{AtomicExtension::OPERATIONS_MEMBER} ?? null) : null;
            $this->objectOperations = \is_array($operations) ? $operations : [];
        }

        $operation = $this->objectOperations[$index] ?? null;

        return $operation instanceof \stdClass ? ($operation->data ?? null) : null;
    }

    /**
     * The URL path a sub-operation addresses (its self link / route), so the synthetic
     * request's URI matches the equivalent direct call. Built from the resolved target,
     * under the type's URI segment; a singleton's path carries no id, however the
     * operation named it.
     */
    private function pathFor(Target $target): string
    {
        $serializer = $this->server->hasSerializerFor($target->type) ? $this->server->serializerFor($target->type) : null;
        $uriType = $serializer instanceof UriTypeAwareInterface && $serializer->uriType() !== '' ? $serializer->uriType() : $target->type;

        $path = '/' . $uriType;
        if ($target->id !== null && !$target->singleton && !$this->server->isSingleton($target->type)) {
            $path .= '/' . $target->id;
        }
        if ($target->relationship !== null) {
            $relation = $this->types->relationNamed($this->server, $target->type, $target->relationship);
            $segment = $relation instanceof AbstractRelationValue ? $relation->uriFieldName() : $target->relationship;
            $path .= ($target->isRelationshipEndpoint ? '/relationships/' : '/') . $segment;
        }

        return $path;
    }

    /**
     * Builds the {@see Target} from a (lid-resolved) {@see Ref}: a relationship ref
     * targets the relationship-linkage endpoint (the atomic relationship operations are
     * the linkage `add`/`update`/`remove`, never the related-resource read).
     */
    private function targetFromRef(Ref $ref): Target
    {
        return new Target(
            $ref->type,
            $ref->id,
            $ref->relationship,
            isRelationshipEndpoint: $ref->relationship !== null,
        );
    }

    /**
     * Builds the {@see Target} from an `href` by matching it against the router: the
     * matched route's `_jsonapi_*` defaults give the type, id, relationship name, and
     * whether it is the relationship-linkage endpoint — exactly what the
     * {@see \haddowg\JsonApiBundle\Operation\TargetResolver} reads on a direct call. An
     * href matching no JSON:API route is unresolvable; one whose route the operation
     * cannot target is invalid. Both point at the operation's `href`.
     *
     * A singleton's route (`/{uriType}` or a relationship under it) builds a
     * {@see Target::singleton()} without an id; {@see resolveSingleton()} resolves the
     * caller's when the operation runs, so a caller with none fails it with a `404`.
     */
    private function targetFromHref(OperationDescriptor $op): Target
    {
        $href = (string) $op->href;
        $pointer = '/' . AtomicExtension::OPERATIONS_MEMBER . '/' . $op->index . '/href';

        if (\str_contains($href, '?') || \str_contains($href, '#')) {
            throw new AtomicHrefInvalid($href, 'must not carry a query string or fragment', $pointer);
        }

        $match = $this->matchHref($href, $pointer);

        $type = $match['_jsonapi_type'] ?? null;
        if (!\is_string($type) || $type === '') {
            throw new AtomicHrefUnresolvable($href, $pointer);
        }
        if (isset($match[JsonApiRouteLoader::ACTION_ATTRIBUTE])) {
            throw new AtomicHrefInvalid($href, 'addresses a custom action, which an atomic operation cannot target', $pointer);
        }

        $id = $match['id'] ?? null;
        $id = \is_string($id) ? $id : null;
        $relationship = $match['relationship'] ?? null;
        $relationship = \is_string($relationship) && $relationship !== '' ? $relationship : null;
        $isRelationshipEndpoint = ($match['_jsonapi_relationship_endpoint'] ?? null) === true;
        $singleton = ($match[TargetResolver::SINGLETON_ATTRIBUTE] ?? null) === true;

        if ($relationship !== null && !$isRelationshipEndpoint) {
            throw new AtomicHrefInvalid($href, 'addresses a related resource; a relationship operation targets its /relationships/ URL', $pointer);
        }
        if ($relationship === null && $id === null && !$singleton && $op->opCode !== AtomicOperationCode::Add) {
            throw new AtomicHrefInvalid($href, \sprintf("addresses a collection; an '%s' targets a single resource or a relationship", $op->opCode->value), $pointer);
        }
        if ($relationship === null && ($id !== null || $singleton) && $op->opCode === AtomicOperationCode::Add) {
            throw new AtomicHrefInvalid($href, "addresses a single resource; an 'add' targets the collection or a relationship", $pointer);
        }

        // The href names the relation by its URI segment; the Target carries its name. An
        // unknown segment stays as it is and answers 404.
        if ($relationship !== null) {
            $relationship = $this->types->relationAtUriSegment($this->server, $type, $relationship)?->name() ?? $relationship;
        }

        if ($singleton) {
            return Target::singleton($type, relationship: $relationship, isRelationshipEndpoint: $isRelationshipEndpoint);
        }

        return new Target($type, $id, $relationship, isRelationshipEndpoint: $isRelationshipEndpoint);
    }

    /**
     * `$target` with the caller's id when it addresses a singleton, resolved once per type
     * for the batch through the batch request.
     *
     * @throws \haddowg\JsonApi\Exception\ResourceNotFound when the type names no resource for the caller
     */
    private function resolveSingleton(Target $target): Target
    {
        if (!$target->singleton || $target->id !== null) {
            return $target;
        }

        $resolved = $this->singletonTargets[$target->type] ??= $this->singletons->resolve($this->server, Target::singleton($target->type), $this->request);

        return $target->withId($resolved->id);
    }

    /**
     * Matches an `href` (its path) against the router and returns the matched route
     * defaults, or throws {@see AtomicHrefUnresolvable} when it matches no route — so a
     * bogus href fails the batch with a clear `4xx` rather than a router exception.
     *
     * The match is **method-agnostic**: the executor only needs the route's defaults
     * (type / id / relationship), not its verb (the operation's `op` carries the verb).
     * The router's request context during a `POST /operations` request has method POST,
     * so matching a `GET`/`PATCH`/`DELETE`-only route path would otherwise throw a
     * {@see MethodNotAllowedException}; the context method is neutralised for the match
     * and restored after, so the defaults resolve regardless of the route's verbs.
     *
     * @return array<string, mixed>
     */
    private function matchHref(string $href, string $pointer): array
    {
        $path = (string) \parse_url($href, \PHP_URL_PATH);
        if ($path === '') {
            $path = $href;
        }

        $context = $this->router->getContext();
        $method = $context->getMethod();

        try {
            // Match against every verb of the path's routes; we want the defaults, not
            // verb validation. GET is set because every addressable JSON:API path has a
            // GET route (a resource/collection/related/relationship read), so the match
            // resolves the defaults without a MethodNotAllowed.
            $context->setMethod('GET');

            return $this->router->match($path);
        } catch (ResourceNotFoundException | MethodNotAllowedException) {
            throw new AtomicHrefUnresolvable($href, $pointer);
        } finally {
            $context->setMethod($method);
        }
    }

    /**
     * Resolves a {@see Ref}'s `lid` to a server `id` via the registry (a `ref` with an
     * `id` already, or with no `lid`, is returned unchanged). A miss throws
     * {@see \haddowg\JsonApi\Exception\LocalIdNotFound}.
     */
    private function resolveRefLid(Ref $ref, LocalIdRegistry $lids): Ref
    {
        if ($ref->lid === null) {
            return $ref;
        }

        return new Ref($ref->type, $lids->resolve($ref->type, $ref->lid), null, $ref->relationship);
    }

    /**
     * Rewrites every `{type, lid}` resource-identifier in the operation's `data` to
     * `{type, id}` via the registry, leaving the rest verbatim. WHICH lids count as
     * references is driven by the target, not by `data`'s shape — the shape alone cannot
     * tell an attribute-less resource object `{type, lid}` from a bare to-one identifier
     * `{type, lid}`. So `$targetsRelationship` (true when the operation addresses a
     * relationship endpoint) disambiguates:
     *  - a RELATIONSHIP endpoint's `data` IS linkage — a single resource-identifier (a
     *    to-one `update`), a list of them (a to-many operation), or `null` (clearing a
     *    to-one): each identifier's own `{type, lid}` is a reference to resolve;
     *  - a RESOURCE endpoint's `data` is a resource object — only the linkage inside its
     *    `relationships[*].data` is a reference; the resource object's OWN top-level `lid`
     *    (the create's local id) is NEVER resolved here (it is registered after the add),
     *    so an attribute-less `add` carrying just `{type, lid}` is left intact.
     *  - `null` (a resource `remove`, or a cleared to-one) is returned unchanged.
     */
    private function resolveDataLids(mixed $data, bool $targetsRelationship, LocalIdRegistry $lids): mixed
    {
        if (!\is_array($data)) {
            return $data;
        }

        // A relationship endpoint's `data` is linkage: a list of identifiers (to-many) or
        // a single identifier (to-one) — each identifier's own lid is a reference.
        if ($targetsRelationship) {
            if (\array_is_list($data)) {
                return \array_map(fn(mixed $item): mixed => $this->resolveIdentifierLid($item, $lids), $data);
            }

            return $this->resolveIdentifierLid($data, $lids);
        }

        // A resource endpoint's `data` is a resource object: only the linkage inside its
        // `relationships[*]` is a reference; the object's own top-level lid is left in place.
        if (\array_key_exists('relationships', $data) && \is_array($data['relationships'])) {
            $data['relationships'] = $this->resolveRelationshipsLids($data['relationships'], $lids);
        }

        return $data;
    }

    /**
     * Resolves the lids in each named relationship's linkage of a resource object's
     * `relationships` member (a to-one `data` identifier, or a to-many `data` list of
     * identifiers).
     *
     * @param array<array-key, mixed> $relationships
     *
     * @return array<array-key, mixed>
     */
    private function resolveRelationshipsLids(array $relationships, LocalIdRegistry $lids): array
    {
        foreach ($relationships as $name => $relationship) {
            if (!\is_array($relationship) || !\array_key_exists('data', $relationship)) {
                continue;
            }

            $linkage = $relationship['data'];
            if (\is_array($linkage) && \array_is_list($linkage)) {
                $relationship['data'] = \array_map(fn(mixed $item): mixed => $this->resolveIdentifierLid($item, $lids), $linkage);
            } elseif (\is_array($linkage)) {
                $relationship['data'] = $this->resolveIdentifierLid($linkage, $lids);
            }

            $relationships[$name] = $relationship;
        }

        return $relationships;
    }

    /**
     * Rewrites one resource-identifier carrying a `lid` to one carrying the resolved
     * `id` (dropping the `lid`, preserving `meta`), leaving an identifier that already
     * names an `id` — or any non-identifier value — untouched. A miss throws
     * {@see \haddowg\JsonApi\Exception\LocalIdNotFound}.
     */
    private function resolveIdentifierLid(mixed $identifier, LocalIdRegistry $lids): mixed
    {
        if (!\is_array($identifier) || !isset($identifier['lid']) || !\is_string($identifier['lid'])) {
            return $identifier;
        }

        $type = $identifier['type'] ?? null;
        if (!\is_string($type)) {
            return $identifier;
        }

        $identifier['id'] = $lids->resolve($type, $identifier['lid']);
        unset($identifier['lid']);

        return $identifier;
    }

    /**
     * Registers `(type, lid) → assigned id` after an `add` created a resource whose
     * `data` carried a `lid`, reading the assigned id off the already-rendered result
     * fragment. A duplicate `(type, lid)` throws
     * {@see \haddowg\JsonApi\Exception\LocalIdConflict}.
     *
     * @param array<string, mixed> $fragment the rendered `{data?, meta?}` result fragment
     */
    private function registerCreatedLid(string $type, mixed $data, array $fragment, LocalIdRegistry $lids): void
    {
        if (!\is_array($data) || !isset($data['lid']) || !\is_string($data['lid'])) {
            return;
        }

        $resource = $fragment['data'] ?? null;
        $id = $resource instanceof \stdClass ? ($resource->id ?? null) : null;
        if (!\is_string($id)) {
            return;
        }

        $lids->register($type, $data['lid'], $id);
    }

    /**
     * Renders a response value object to its `{data?, meta?}` result-object fragment —
     * the only members the extension allows in a result object. The response is rendered
     * through core's own render seam ({@see \haddowg\JsonApi\Response\AbstractResponse::toPsrResponse()}),
     * then decoded, and only `data`/`meta` are kept (never `links`/`included`/`jsonapi`).
     * The decode keeps JSON objects as `\stdClass` so an empty map the render wrote as
     * `{}` is re-encoded into `atomic:results` as `{}`, not `[]`.
     *
     * @return array<string, mixed>
     */
    private function fragmentOf(object $response, JsonApiOperationInterface $operation): array
    {
        \assert($response instanceof \haddowg\JsonApi\Response\AbstractResponse);

        $psr = $response->toPsrResponse($this->server, $this->request);
        $body = (string) $psr->getBody();
        if ($body === '') {
            return [];
        }

        if ($this->documentMeta !== null && !($operation instanceof DeleteResourceOperation && !$response instanceof MetaResponse)) {
            $declared = $this->documentMeta->forOperation($this->server, $operation, $psr->getStatusCode());
            $document = $declared->isEmpty() ? null : \json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
            if (\is_array($document)) {
                $declared->assertSatisfiedBy(\is_array($document['meta'] ?? null) ? $document['meta'] : []);
            }
            $rendered = \json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
            if (\is_array($rendered)) {
                $server = $this->server;
                \haddowg\JsonApi\Resource\RenderedMeta::assertConforms(
                    $rendered,
                    static fn(string $type): ?object => $server->hasSerializerFor($type) ? $server->serializerFor($type) : null,
                );
            }
        }

        $decoded = \json_decode($body, false, 512, \JSON_THROW_ON_ERROR);
        if (!$decoded instanceof \stdClass) {
            return [];
        }

        $fragment = [];
        if (\property_exists($decoded, 'data')) {
            $fragment['data'] = $decoded->data;
        }
        if (\property_exists($decoded, 'meta')) {
            $fragment['meta'] = $decoded->meta;
        }

        return $fragment;
    }
}
