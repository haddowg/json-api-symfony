<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApiBundle\Attribute\AsJsonApiSerializer;
use haddowg\JsonApiBundle\Operation\Operation;

#[AsJsonApiSerializer(type: 'shows', operations: [Operation::FetchOne, Operation::FetchCollection])]
final class IrShowSerializer extends IrStandaloneSerializer
{
    protected function type(): string
    {
        return 'shows';
    }
}
