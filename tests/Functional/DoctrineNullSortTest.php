<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\NullSort\NsDoctrineKernel;

final class DoctrineNullSortTest extends DoctrineNullSortTestCase
{
    protected static function getKernelClass(): string
    {
        return NsDoctrineKernel::class;
    }
}
