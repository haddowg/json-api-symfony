<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Operation;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\DataPersister\DataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\IdentifiesInverseRelationInterface;

/**
 * Finds what the member-move rule reads: the related type's to-one back to the parent,
 * whose `cannotReplace()` a write through the parent's relation has to respect, and where
 * a moved member sits in the linkage the client sent.
 *
 * @internal
 */
final class MemberMoveRule
{
    /**
     * The to-one of `$relation`'s related type that holds the parent of `$type`: the
     * relation its foreign key names, else the one the persister identifies, else the
     * related type's only to-one to `$type`. `null` when there is none to read, as for a
     * foreign key held in a plain field.
     */
    public static function inverseOf(Server $server, string $type, RelationInterface $relation, ?DataPersisterInterface $persister): ?RelationInterface
    {
        if (ForeignKey::nameOf($relation) !== null && !RelationFillHook::declaredOn($relation)) {
            return ForeignKey::of($relation, $server)?->toOne;
        }

        $relatedType = $relation->relatedTypes()[0] ?? '';
        if (\count($relation->relatedTypes()) !== 1 || !$server->hasResourceFor($relatedType)) {
            return null;
        }

        $candidates = [];
        foreach ($server->resourceFor($relatedType)->allFields() as $field) {
            if ($field instanceof RelationInterface && !$field->isToMany() && !$field->isHidden() && \in_array($type, $field->relatedTypes(), true)) {
                $candidates[] = $field;
            }
        }

        if ($persister instanceof IdentifiesInverseRelationInterface) {
            return $persister->inverseOf($type, $relation, $relatedType, $candidates);
        }

        return \count($candidates) === 1 ? $candidates[0] : null;
    }

    /**
     * Each identifier of `$sent` naming the member `$id`, keyed by its position in the
     * linkage as the client sent it.
     *
     * @return array<int, ResourceIdentifier>
     */
    public static function positionsOf(ToOneRelationship|ToManyRelationship $sent, string $id): array
    {
        $identifiers = $sent instanceof ToManyRelationship ? $sent->resourceIdentifiers : \array_filter([$sent->resourceIdentifier]);
        $positions = [];
        foreach (\array_values($identifiers) as $position => $identifier) {
            if ($identifier->id !== null && \strcasecmp($identifier->id, $id) === 0) {
                $positions[$position] = $identifier;
            }
        }

        return $positions;
    }
}
