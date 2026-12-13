<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiBundle\DataPersister\DataPersisterInterface;

/**
 * Writes the parents without a transaction.
 */
final readonly class BcPlainPersister implements DataPersisterInterface
{
    public function __construct(private DataPersisterInterface $inner) {}

    public function supports(string $type): bool
    {
        return $type === 'bcParents';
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
}
