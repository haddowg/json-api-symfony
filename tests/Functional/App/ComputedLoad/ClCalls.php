<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

/**
 * Counts how many times each computed relation's closure runs.
 */
final class ClCalls
{
    /**
     * @var array<string, int>
     */
    public static array $calls = [];

    public static function count(string $relation): void
    {
        self::$calls[$relation] = (self::$calls[$relation] ?? 0) + 1;
    }

    public static function of(string $relation): int
    {
        return self::$calls[$relation] ?? 0;
    }

    public static function reset(): void
    {
        self::$calls = [];
    }
}
