<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Operation\Operation;

#[AsJsonApiResource(entity: Squad::class, operations: [Operation::FetchOne, Operation::Create])]
final class DoctrineSquadResource extends SquadResource {}
