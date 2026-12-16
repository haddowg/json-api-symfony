<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\WriteNarrowing\WriteNarrowingInMemoryTestKernel;

final class InMemoryWriteNarrowingTest extends WriteNarrowingConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return WriteNarrowingInMemoryTestKernel::class;
    }
}
