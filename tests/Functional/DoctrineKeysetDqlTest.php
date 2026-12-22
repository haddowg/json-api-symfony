<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql\KeysetDqlDoctrineTestKernel;

final class DoctrineKeysetDqlTest extends KeysetDqlConformanceTestCase
{
    use SeedsKeysetDqlTeams;

    protected static function getKernelClass(): string
    {
        return KeysetDqlDoctrineTestKernel::class;
    }
}
