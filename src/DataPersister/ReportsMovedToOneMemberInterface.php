<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister;

use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * A capability a {@see DataPersisterInterface} MAY implement when replacing a to-one can
 * take the related resource from another parent: a has-one whose key is on the related
 * row. Before the replace is applied, the handler asks whether the member would move, so
 * the move can be authorized against the member and the parent it leaves, as
 * {@see ReportsMovedMembersInterface} does for a to-many.
 *
 * The Doctrine persister does not implement it: it sets a to-one on the parent's own
 * property, and Doctrine stores nothing for the inverse side of a one-to-one, so no row
 * changes parent. A relation declared with a foreign key reports its moves without it.
 */
interface ReportsMovedToOneMemberInterface
{
    /**
     * The member `$linkage` names when replacing would attach it to `$parent` and it does
     * not already belong to it, with the parent it leaves, or `null` when nothing moves.
     */
    public function movedToOneMember(string $type, object $parent, RelationInterface $relation, ToOneRelationship $linkage): ?MovedMember;
}
