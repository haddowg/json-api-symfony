<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Event;

use haddowg\JsonApiBundle\Hook\HookContext;

/**
 * Dispatched once for each entity to check before the request's transaction commits,
 * after every write has been applied: inside a single write once it has written, inside
 * an Atomic Operations batch after the batch's last operation.
 *
 * It fires for every entity a write changed whose type's resource implements
 * {@see \haddowg\JsonApiBundle\Hook\ValidatesBeforeCommitInterface}, and for every entity
 * a {@see \haddowg\JsonApiBundle\Hook\NamesParentsToValidateInterface} child named or a
 * hook or action queued, whatever its type. A subscriber that throws a
 * {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface} fails the request; the
 * checks of the other entities still run, so the client sees every failure at once, and
 * the whole request rolls back.
 */
final class BeforeCommitEvent
{
    public function __construct(
        public readonly object $entity,
        public readonly string $type,
        public readonly HookContext $context,
    ) {}
}
