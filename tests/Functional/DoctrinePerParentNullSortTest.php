<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\NullSort\NsPerParentKernel;

final class DoctrinePerParentNullSortTest extends DoctrineNullSortTestCase
{
    protected static function getKernelClass(): string
    {
        return NsPerParentKernel::class;
    }
}
