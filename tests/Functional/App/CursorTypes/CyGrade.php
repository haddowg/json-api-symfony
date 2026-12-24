<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

/**
 * A grade its column holds as a number, which the case's value isn't.
 */
enum CyGrade: string
{
    case Low = 'low';
    case Mid = 'mid';
    case High = 'high';

    public function level(): int
    {
        return match ($this) {
            self::Low => 1,
            self::Mid => 2,
            self::High => 3,
        };
    }
}
