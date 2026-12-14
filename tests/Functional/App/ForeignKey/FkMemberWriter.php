<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiBundle\DataPersister\DataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\Doctrine\DoctrineDataPersister;
use haddowg\JsonApiBundle\DataPersister\TransactionalDataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\WritesForeignKeysInterface;

/**
 * The members' own persister, wrapping the Doctrine one, so a team's relationship writes reach
 * the members' foreign keys through a persister that isn't the team's.
 */
final class FkMemberWriter implements DataPersisterInterface, TransactionalDataPersisterInterface, WritesForeignKeysInterface
{
    public function __construct(private readonly DoctrineDataPersister $inner) {}

    public function supports(string $type): bool
    {
        return $type === 'fk-members';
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
        return $this->inner->mutateRelationship($type, $entity, $relation, $linkage, $mode, $flush);
    }

    public function requiresForeignKey(string $relatedType, ForeignKey $foreignKey): bool
    {
        return $this->inner->requiresForeignKey($relatedType, $foreignKey);
    }

    public function writeForeignKey(string $relatedType, ForeignKey $foreignKey, object $parent, mixed $parentKey, array $attach, array $detach, bool $flush = true): void
    {
        $this->inner->writeForeignKey($relatedType, $foreignKey, $parent, $parentKey, $attach, $detach, $flush);
    }

    public function beginTransaction(): void
    {
        $this->inner->beginTransaction();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollback(): void
    {
        $this->inner->rollback();
    }
}
