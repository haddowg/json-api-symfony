<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Tests;

use PHPUnit\Framework\Attributes\Group;

/**
 * Partitioned pages read in one windowed query, the example app's default.
 */
#[Group('spec:fetching-pagination')]
final class PartitionedPagesTest extends PartitionedPagesTestCase
{
    protected function windowFunctions(): bool
    {
        return true;
    }
}
