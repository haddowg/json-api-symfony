<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Hook;

/**
 * Checks an entity against the state the whole request leaves behind, once every write
 * has been applied and before the transaction commits. Implement it on a type's resource.
 *
 * It runs for each entity of the type that a create, an update or a relationship write
 * changed, each one a {@see NamesParentsToValidateInterface} child named, and each one
 * queued through {@see HookContext::validateBeforeCommit()} or
 * {@see \haddowg\JsonApiBundle\Action\ActionContext::validateBeforeCommit()}. Inside an
 * Atomic Operations batch it runs once, after the batch's last operation. An entity the
 * request deleted is skipped.
 *
 * Throw a {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface} to fail the request
 * and roll everything back. Its pointers are relative to this entity's resource document,
 * such as `/data/attributes/title` or `/data/relationships/entries`; the bundle moves them
 * to where the client can find the entity in the request. It only validates: a change it
 * makes to the entity is not written.
 */
interface ValidatesBeforeCommitInterface
{
    public function validateBeforeCommit(object $entity, HookContext $context): void;
}
