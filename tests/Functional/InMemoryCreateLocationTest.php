<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation\ClInMemoryTestKernel;

final class InMemoryCreateLocationTest extends CreateLocationConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return ClInMemoryTestKernel::class;
    }
}
