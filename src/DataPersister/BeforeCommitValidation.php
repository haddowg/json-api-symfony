<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApi\Exception\BeforeCommitValidationFailed;
use haddowg\JsonApi\Exception\CarriesResponseHeadersInterface;
use haddowg\JsonApi\Exception\JsonApiExceptionInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\Event\BeforeCommitEvent;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\NamesParentsToValidateInterface;
use haddowg\JsonApiBundle\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiBundle\Server\ServerProvider;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Collects the entities to check before a write commits, and checks them.
 *
 * {@see WriteTransaction} opens a scope around each write and the Atomic Operations backend
 * one around a whole batch; a write nested in another, including each operation of a batch,
 * joins the outer scope. The handler records what each write changed, deleted and named
 * through {@see NamesParentsToValidateInterface}, and hooks and actions queue more through
 * their contexts. Once the outermost write has applied everything, {@see validate()} flushes
 * pending changes and dispatches a {@see BeforeCommitEvent} for each entity, in the order it
 * joined, and throws one {@see BeforeCommitValidationFailed} carrying every failure.
 *
 * It is one instance per request, and `kernel.reset` clears it between the requests a
 * worker serves.
 *
 * @internal queue an entity through {@see HookContext::validateBeforeCommit()} or
 *           {@see \haddowg\JsonApiBundle\Action\ActionContext::validateBeforeCommit()}
 */
final class BeforeCommitValidation implements ResetInterface
{
    private int $depth = 0;

    private bool $batch = false;

    private ?JsonApiRequestInterface $request = null;

    private ?string $serverName = null;

    private ?Server $server = null;

    /**
     * The batch operation running now, and the `lid` its resource object carries.
     */
    private ?int $operation = null;

    private ?string $operationLid = null;

    /**
     * Every entity the scope's writes touched, keyed by object id.
     *
     * @var array<int, BeforeCommitEntry>
     */
    private array $entries = [];

    /**
     * The ids of the entities to check, in the order they joined.
     *
     * @var list<int>
     */
    private array $set = [];

    /**
     * @var array<int, true>
     */
    private array $joined = [];

    /**
     * @param array<string, string> $entityClassByType the declared `type → entity class` map
     */
    public function __construct(
        private readonly ServerProvider $servers,
        private readonly TypeMetadataResolver $types,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly array $entityClassByType = [],
        private readonly ?EntityManagerInterface $entityManager = null,
    ) {}

    /**
     * Opens a write's scope. Only the outermost scope keeps the request, server and batch
     * flag it is given.
     */
    public function open(?JsonApiRequestInterface $request = null, ?Server $server = null, bool $batch = false): void
    {
        if ($this->depth++ > 0) {
            return;
        }

        $this->clear();
        $this->batch = $batch;
        if ($request !== null) {
            $this->remember($request, $server);
        }
    }

    /**
     * Closes the innermost scope; closing the outermost forgets everything it collected.
     */
    public function close(): void
    {
        if ($this->depth === 0) {
            return;
        }

        if (--$this->depth === 0) {
            $this->clear();
        }
    }

    /**
     * Sets the batch operation that runs next, and the `lid` of the resource it creates.
     */
    public function atOperation(int $index, ?string $lid): void
    {
        $this->operation = $index;
        $this->operationLid = $lid;
    }

    /**
     * Records that a write created, updated or changed a relationship of `$entity` as
     * `$type`; it joins the entities to check when the type's resource validates before
     * commit. `$primary` marks the resource whose document the request sent.
     */
    public function written(Server $server, string $type, object $entity, JsonApiRequestInterface $request, bool $creating = false, bool $primary = false): void
    {
        if ($this->depth === 0) {
            return;
        }

        $this->remember($request, $server);
        $id = $this->entry($entity);
        $this->entries[$id]->type = $type;
        if ($this->operation !== null) {
            $this->entries[$id]->writtenBy = $this->operation;
            if ($creating && $this->operationLid !== null) {
                $this->entries[$id]->lid = $this->operationLid;
            }
        }
        if ($primary && !$this->batch) {
            $this->entries[$id]->primary = true;
        }

        if ($this->types->resourceFor($server, $type) instanceof ValidatesBeforeCommitInterface) {
            $this->join($id, $request, self::serverNameOf($request));
        }
    }

    /**
     * Queues the parents `$type`'s resource names for `$entity`, when it names any.
     */
    public function nameParentsOf(Server $server, string $type, object $entity, JsonApiRequestInterface $request): void
    {
        if ($this->depth === 0) {
            return;
        }

        $resource = $this->types->resourceFor($server, $type);
        if (!$resource instanceof NamesParentsToValidateInterface) {
            return;
        }

        $serverName = self::serverNameOf($request);
        foreach ($resource->parentsToValidate($entity, new HookContext($request, $serverName, $type, beforeCommit: $this)) as $parent) {
            if (!\is_object($parent)) {
                throw new \LogicException(\sprintf(
                    '%s::parentsToValidate() must return objects, got %s.',
                    $resource::class,
                    \get_debug_type($parent),
                ));
            }

            $this->queue($parent, $request, $serverName);
        }
    }

    /**
     * Records that the request deleted `$entity`, so it is never checked.
     */
    public function deleted(object $entity): void
    {
        if ($this->depth === 0) {
            return;
        }

        $this->entries[$this->entry($entity)]->deleted = true;
    }

    /**
     * Adds `$entity` to the entities to check before the current write commits.
     *
     * @throws \LogicException when no write is running
     */
    public function queue(object $entity, JsonApiRequestInterface $request, ?string $serverName = null): void
    {
        if ($this->depth === 0) {
            throw new \LogicException(\sprintf(
                'An entity of class "%s" was queued to validate before commit outside any write. Queue it from a before hook, a writing action or another before-commit check.',
                $entity::class,
            ));
        }

        $serverName ??= self::serverNameOf($request);
        $this->remember($request, null, $serverName);
        $id = $this->entry($entity);
        if ($this->operation !== null) {
            $this->entries[$id]->namedBy ??= $this->operation;
        }
        $this->join($id, $request, $serverName);
    }

    /**
     * Checks every entity collected, once the outermost write has applied everything and
     * before it commits. A nested scope leaves it to the outermost.
     *
     * @throws BeforeCommitValidationFailed carrying the errors of every check that failed
     */
    public function validate(): void
    {
        if ($this->depth !== 1 || $this->set === []) {
            return;
        }

        // The checks read the database, so they see the writes the request left unflushed.
        if ($this->entityManager !== null && $this->entityManager->isOpen() && $this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->flush();
        }

        $server = $this->server ?? $this->servers->get($this->serverName);

        // An entity a check queues is checked too, as having been named by no operation.
        $operation = $this->operation;
        $this->operation = null;

        $errors = [];
        $failed = null;
        try {
            // The set can grow while it is walked.
            for ($position = 0; $position < \count($this->set); ++$position) {
                $id = $this->set[$position];
                $entry = $this->entries[$id];
                if ($entry->deleted) {
                    continue;
                }

                $type = $entry->type ?? $this->typeOf($server, $entry->entity);
                $entry->type = $type;
                $request = $entry->request ?? $this->request;
                \assert($request !== null);
                $context = new HookContext($request, $entry->serverName ?? $this->serverName ?? ServerProvider::DEFAULT_SERVER, $type, beforeCommit: $this);

                try {
                    $this->dispatcher?->dispatch(new BeforeCommitEvent($type, $entry->entity, $context));
                } catch (JsonApiExceptionInterface $exception) {
                    \array_push($errors, ...$this->locate($exception, $server, $type, $entry)->getErrors());
                    $failed ??= $exception;
                }
            }
        } finally {
            $this->operation = $operation;
        }

        if ($failed === null || $errors === []) {
            return;
        }

        throw new BeforeCommitValidationFailed(
            $errors,
            $failed instanceof CarriesResponseHeadersInterface ? $failed->responseHeaders() : [],
            previous: $failed,
        );
    }

    /**
     * Refuses a write that ran without a transaction once it leaves entities to check:
     * with nothing to roll back, a failed check could not undo it.
     *
     * @throws \LogicException
     */
    public function refuseWithoutTransaction(): void
    {
        if ($this->depth !== 1) {
            return;
        }

        $pending = [];
        foreach ($this->set as $id) {
            $entry = $this->entries[$id];
            if (!$entry->deleted) {
                $pending[] = \sprintf('type "%s"', $entry->type ?? $this->typeOf($this->server ?? $this->servers->get($this->serverName), $entry->entity));
            }
        }

        if ($pending === []) {
            return;
        }

        throw new \LogicException(\sprintf(
            'A write left %s to validate before commit, but it ran without a transaction, so a failed check would have nothing to roll back. Back the write with a persister that implements %s.',
            \implode(', ', \array_unique($pending)),
            TransactionalDataPersisterInterface::class,
        ));
    }

    public function reset(): void
    {
        $this->depth = 0;
        $this->clear();
    }

    /**
     * The name of the server a request dispatched on.
     */
    public static function serverNameOf(JsonApiRequestInterface $request): string
    {
        $name = $request->getAttribute('_jsonapi_server');

        return \is_string($name) && $name !== '' ? $name : ServerProvider::DEFAULT_SERVER;
    }

    private function clear(): void
    {
        $this->batch = false;
        $this->request = null;
        $this->serverName = null;
        $this->server = null;
        $this->operation = null;
        $this->operationLid = null;
        $this->entries = [];
        $this->set = [];
        $this->joined = [];
    }

    private function remember(JsonApiRequestInterface $request, ?Server $server, ?string $serverName = null): void
    {
        if ($this->request !== null) {
            return;
        }

        $this->request = $request;
        $this->serverName = $serverName ?? self::serverNameOf($request);
        $this->server = $server;
    }

    private function entry(object $entity): int
    {
        $id = \spl_object_id($entity);
        $this->entries[$id] ??= new BeforeCommitEntry($entity);

        return $id;
    }

    private function join(int $id, JsonApiRequestInterface $request, string $serverName): void
    {
        if (!isset($this->joined[$id])) {
            $this->joined[$id] = true;
            $this->set[] = $id;
            $this->entries[$id]->request = $request;
            $this->entries[$id]->serverName = $serverName;
        }
    }

    private function locate(JsonApiExceptionInterface $exception, Server $server, string $type, BeforeCommitEntry $entry): BeforeCommitValidationFailed
    {
        if (!$this->batch) {
            return BeforeCommitValidationFailed::inSingleWrite($exception, new ResourceIdentifier($type, id: $server->serializerFor($type)->getId($entry->entity)), $entry->primary);
        }

        $identifier = $entry->lid !== null
            ? new ResourceIdentifier($type, lid: $entry->lid)
            : new ResourceIdentifier($type, id: $server->serializerFor($type)->getId($entry->entity));

        return BeforeCommitValidationFailed::inBatch($exception, $identifier, $entry->writtenBy, $entry->namedBy);
    }

    /**
     * The type a named or queued entity is checked as, resolved as a polymorphic
     * relation's target is: the types mapped to the nearest class of its hierarchy, else
     * the types mapped to no class, narrowed to those whose serializer's `getType()`
     * claims it.
     *
     * @throws \LogicException when no type, or more than one, serves the entity's class
     */
    private function typeOf(Server $server, object $entity): string
    {
        $registered = \array_values(\array_filter($server->resources()->types(), static fn(string $type): bool => $server->hasSerializerFor($type)));

        $mapped = [];
        for ($class = $entity::class; $class !== false && $mapped === []; $class = \get_parent_class($class)) {
            foreach ($registered as $type) {
                if (($this->entityClassByType[$type] ?? null) === $class) {
                    $mapped[] = $type;
                }
            }
        }
        if (\count($mapped) === 1) {
            return $mapped[0];
        }

        $candidates = $mapped !== [] ? $mapped : \array_values(\array_filter($registered, fn(string $type): bool => !isset($this->entityClassByType[$type])));
        $claimed = [];
        foreach ($candidates as $type) {
            try {
                if ($server->serializerFor($type)->getType($entity) === $type) {
                    $claimed[] = $type;
                }
            } catch (\Throwable) {
                // Not this serializer's object.
            }
        }

        if (\count($claimed) === 1) {
            return $claimed[0];
        }

        if ($claimed === []) {
            throw new \LogicException(\sprintf(
                'An entity of class "%s" was named to validate before commit, but no JSON:API type registered on the server serves it.',
                $entity::class,
            ));
        }

        throw new \LogicException(\sprintf(
            'An entity of class "%s" was named to validate before commit, but several JSON:API types serve that class (%s), so the type to check it as is ambiguous. Override getType() on their resources to tell them apart by class.',
            $entity::class,
            \implode(', ', $claimed),
        ));
    }
}
