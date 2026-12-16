<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiBundle\DataPersister\DataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataPersister\MovedMember;
use haddowg\JsonApiBundle\DataPersister\ReportsMovedToOneMemberInterface;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;

/**
 * Stores squads in memory and treats `captain` as a has-one: a member captains one squad,
 * so naming another squad's captain takes them from it.
 */
final class SquadPersister implements DataPersisterInterface, ReportsMovedToOneMemberInterface
{
    public function __construct(
        private readonly InMemoryDataPersister $inner,
        private readonly InMemoryDataProvider $squads,
        private readonly InMemoryDataProvider $members,
    ) {}

    public function supports(string $type): bool
    {
        return $this->inner->supports($type);
    }

    public function instantiate(string $type): object
    {
        return $this->inner->instantiate($type);
    }

    public function create(string $type, object $entity): object
    {
        return $this->inner->create($type, $entity);
    }

    public function update(string $type, object $entity): object
    {
        return $this->inner->update($type, $entity);
    }

    public function delete(string $type, object $entity): void
    {
        $this->inner->delete($type, $entity);
    }

    public function mutateRelationship(string $type, object $entity, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage, Mode $mode, bool $flush = true): object
    {
        if ($linkage instanceof ToOneRelationship && $relation->name() === 'captain') {
            $captain = $this->captain($linkage);
            foreach ($this->squads->store()->all() as $squad) {
                if ($squad instanceof Squad && $squad !== $entity && $captain !== null && $squad->captain === $captain) {
                    $squad->captain = null;
                }
            }
        }

        return $this->inner->mutateRelationship($type, $entity, $relation, $linkage, $mode, $flush);
    }

    public function movedToOneMember(string $type, object $parent, RelationInterface $relation, ToOneRelationship $linkage): ?MovedMember
    {
        $captain = $relation->name() === 'captain' ? $this->captain($linkage) : null;
        if ($captain === null || ($parent instanceof Squad && $parent->captain === $captain)) {
            return null;
        }

        foreach ($this->squads->store()->all() as $squad) {
            if ($squad instanceof Squad && $squad->captain === $captain) {
                return new MovedMember($captain, $squad);
            }
        }

        return new MovedMember($captain, null);
    }

    private function captain(ToOneRelationship $linkage): ?object
    {
        $id = $linkage->resourceIdentifier?->id;

        return $id === null ? null : $this->members->fetchOne('fk-members', $id);
    }
}
