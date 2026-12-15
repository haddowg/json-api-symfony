<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Operation\Operation;

/**
 * Adds `captain`, a to-one {@see SquadPersister} reports moves for.
 */
#[AsJsonApiResource(operations: [Operation::FetchOne, Operation::Create, Operation::Update])]
final class InMemorySquadResource extends SquadResource
{
    public function fields(): array
    {
        return [...parent::fields(), HasOne::make('captain', 'fk-members')->nullable()];
    }
}
