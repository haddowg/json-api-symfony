<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded\IeInMemoryKernel;

final class InMemoryInverseEncodedTest extends InverseEncodedConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return IeInMemoryKernel::class;
    }

    protected function afterBoot(): void
    {
        IeInMemoryKernel::reset();
    }
}
