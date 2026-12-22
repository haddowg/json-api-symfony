<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\Through\ThroughInMemoryTestKernel;

/**
 * {@see WhereMatchesConformanceTestCase} on the in-memory provider: core's array filter
 * handler negates a toggle's children plainly and compares columns in PHP.
 */
final class InMemoryWhereMatchesTest extends WhereMatchesConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return ThroughInMemoryTestKernel::class;
    }

    protected static function brokenKernel(): string
    {
        return ThroughInMemoryTestKernel::class;
    }
}
