<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection\RoFactory;
use haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection\RoInMemoryTestKernel;

final class InMemoryReadOnlyRelationshipRejectionTest extends ReadOnlyRelationshipRejectionConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return RoInMemoryTestKernel::class;
    }

    protected function afterBoot(): void
    {
        RoFactory::reset();
    }
}
