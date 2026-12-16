<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister;

use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * A capability a {@see DataPersisterInterface} MAY implement when it knows which to-one
 * of the related type holds the parent of a relation it writes. The handler asks before a
 * write that would move a member, to read that to-one's `cannotReplace()` declaration.
 *
 * Without it the handler takes the related type's only to-one back to the parent type,
 * and applies no rule when the related type declares several.
 */
interface IdentifiesInverseRelationInterface
{
    /**
     * The one of `$candidates`, the related type's to-one relations to `$type`, that
     * stores the parent `$relation` reads its members by, or `null` when none does.
     *
     * @param list<RelationInterface> $candidates
     */
    public function inverseOf(string $type, RelationInterface $relation, string $relatedType, array $candidates): ?RelationInterface;
}
