<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder;

use haddowg\JsonApi\Collection\LinkRows\LinkRowWritePlan;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiBundle\DataPersister\DataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\DefersRelationshipWritesInterface;
use haddowg\JsonApiBundle\DataPersister\Doctrine\DoctrineDataPersister;
use haddowg\JsonApiBundle\DataPersister\TransactionalDataPersisterInterface;
use haddowg\JsonApiBundle\DataPersister\WritesLinkRowsInterface;
use haddowg\JsonApiBundle\DataPersister\WritesPositionsInterface;

/**
 * The shelves' persister, wrapping the Doctrine one, whose `update()` saves nothing itself:
 * like a persister that overrides `update()` without calling the one it extends, it never
 * writes the relationship changes the Doctrine persister holds.
 */
final class UpdateSkippingPersister implements DataPersisterInterface, TransactionalDataPersisterInterface, DefersRelationshipWritesInterface, WritesLinkRowsInterface, WritesPositionsInterface
{
    public function __construct(private readonly DoctrineDataPersister $inner) {}

    public function supports(string $type): bool
    {
        return $type === 'shelves';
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
        return $entity;
    }

    public function delete(string $type, object $entity): void
    {
        $this->inner->delete($type, $entity);
    }

    public function mutateRelationship(string $type, object $entity, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage, Mode $mode, bool $flush = true): object
    {
        return $this->inner->mutateRelationship($type, $entity, $relation, $linkage, $mode, $flush);
    }

    public function mutatePositioned(string $type, object $entity, RelationInterface $relation, ToManyRelationship $linkage, Mode $mode, string $column, bool $flush = true): object
    {
        return $this->inner->mutatePositioned($type, $entity, $relation, $linkage, $mode, $column, $flush);
    }

    public function writePositions(object $parent, array $current, array $target, array $rows, string $column, bool $flush = true): void
    {
        $this->inner->writePositions($parent, $current, $target, $rows, $column, $flush);
    }

    public function writeLinkRows(object $parent, MorphToMany $relation, LinkRowWritePlan $plan, bool $flush = true): object
    {
        return $this->inner->writeLinkRows($parent, $relation, $plan, $flush);
    }

    public function defer(\Closure $write): void
    {
        $this->inner->defer($write);
    }

    public function writeDeferred(): void
    {
        $this->inner->writeDeferred();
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
