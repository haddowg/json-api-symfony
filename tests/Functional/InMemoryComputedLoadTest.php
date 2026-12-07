<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad\ClInMemoryTestKernel;

/**
 * {@see ComputedLoadConformanceTestCase} against the in-memory provider, whose rows
 * have nothing to load.
 */
final class InMemoryComputedLoadTest extends ComputedLoadConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return ClInMemoryTestKernel::class;
    }

    /**
     * The provider checks every relation the read can render holds objects, not raw ids,
     * before the walk, so it runs each closure once more.
     */
    protected function runsPerParent(): int
    {
        return 2;
    }
}
