<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

/**
 * A number with no text of its own.
 */
final readonly class CyRank
{
    public function __construct(public int $value) {}
}
