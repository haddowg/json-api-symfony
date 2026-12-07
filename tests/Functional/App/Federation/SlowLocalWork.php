<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Federation;

use haddowg\JsonApiBundle\DataProvider\RelatedIncludeBatcher;

/**
 * Local work that takes a while, for the socket tests: the next read of a lead's agent that
 * the include walk makes sleeps for the time a test sets, once. Reads outside the walk,
 * before it and while rendering, stay fast.
 */
final class SlowLocalWork
{
    public static int $nextMs = 0;

    public static function run(): void
    {
        if (self::$nextMs <= 0) {
            return;
        }
        foreach (\debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === RelatedIncludeBatcher::class && $frame['function'] === 'walkLevels') {
                \usleep(1000 * self::$nextMs);
                self::$nextMs = 0;

                return;
            }
        }
    }
}
