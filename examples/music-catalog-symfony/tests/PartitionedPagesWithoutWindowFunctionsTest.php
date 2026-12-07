<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Tests;

use PHPUnit\Framework\Attributes\Group;

/**
 * Partitioned pages read one partition at a time, with `json_api.doctrine.window_functions`
 * off.
 */
#[Group('spec:fetching-pagination')]
final class PartitionedPagesWithoutWindowFunctionsTest extends PartitionedPagesTestCase
{
    protected static function getKernelClass(): string
    {
        return WithoutWindowFunctionsKernel::class;
    }

    protected function windowFunctions(): bool
    {
        return false;
    }
}
