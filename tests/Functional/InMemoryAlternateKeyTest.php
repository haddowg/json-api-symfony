<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkInMemoryKernel;

final class InMemoryAlternateKeyTest extends AlternateKeyConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return AkInMemoryKernel::class;
    }

    protected function afterBoot(): void
    {
        AkInMemoryKernel::reset();
    }
}
