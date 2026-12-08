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
}
