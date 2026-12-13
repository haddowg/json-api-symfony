<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Hook;

/**
 * Names the entities a write to one of this type's entities can break, so each is
 * checked before the transaction commits. Implement it on a child type's resource, for a
 * parent whose rule depends on its children.
 *
 * It is called for an entity of the type that a create, update, delete or relationship
 * write changes. An update or relationship write calls it twice, with the entity as it
 * was and as it is, so moving a child from one parent to another checks both. On an
 * update the first call gets the snapshot `beforeUpdate()` receives as `$original`. A
 * delete calls it once, before the entity is deleted.
 *
 * Each parent returned is checked through its own type's
 * {@see ValidatesBeforeCommitInterface} and the
 * {@see \haddowg\JsonApiBundle\Event\BeforeCommitEvent}, once per request however often it
 * is named, and not at all when the request deleted it.
 */
interface NamesParentsToValidateInterface
{
    /**
     * @return iterable<object>
     */
    public function parentsToValidate(object $entity, HookContext $context): iterable;
}
