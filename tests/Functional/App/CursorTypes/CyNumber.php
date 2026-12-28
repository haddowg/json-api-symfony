<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

/**
 * A number whose text isn't what its column holds.
 */
final readonly class CyNumber implements \Stringable
{
    public function __construct(public int $value) {}

    public function __toString(): string
    {
        return 'no. ' . $this->value;
    }
}
