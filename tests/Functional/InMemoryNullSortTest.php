<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\NullSort\NsInMemoryKernel;

final class InMemoryNullSortTest extends NullSortConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return NsInMemoryKernel::class;
    }
}
