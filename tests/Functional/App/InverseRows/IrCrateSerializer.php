<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApiBundle\Attribute\AsJsonApiSerializer;
use haddowg\JsonApiBundle\Operation\Operation;

#[AsJsonApiSerializer(type: 'crates', server: ['default', 'archive'], operations: [Operation::FetchOne, Operation::FetchCollection])]
final class IrCrateSerializer extends IrStandaloneSerializer
{
    protected function type(): string
    {
        return 'crates';
    }
}
