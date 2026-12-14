<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderInMemoryTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderShelf;

/**
 * The write order over the in-memory store, which holds the models themselves: the hook
 * sees the members written, and there is no separate copy to read as stored.
 */
final class InMemoryWriteOrderTest extends WriteOrderConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return OrderInMemoryTestKernel::class;
    }

    protected function stored(): ?array
    {
        return null;
    }

    protected function snapshot(OrderShelf $shelf): ?array
    {
        return null;
    }

    protected function assertStoredAsBefore(array $expected, mixed $actual, string $message): void
    {
        self::assertNull($actual, $message);
    }
}
