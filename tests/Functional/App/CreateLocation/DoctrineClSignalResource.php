<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Operation\Operation;

#[AsJsonApiResource(entity: ClSignal::class, operations: [Operation::Create])]
final class DoctrineClSignalResource extends ClSignalResource {}
