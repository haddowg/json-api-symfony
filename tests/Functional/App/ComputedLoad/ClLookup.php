<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

/**
 * Resolves the ids an import or folder stores to the objects its closures return: a
 * Doctrine reference, which loads nothing, or the in-memory row.
 */
interface ClLookup
{
    public function user(int $id): ?object;

    public function team(int $id): ?object;

    public function badge(int $userId, string $code): ?object;
}
