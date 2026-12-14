<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Atomic;

/**
 * The in-memory `drafts` model of the atomic kernels' opt-out witness.
 */
final class Draft
{
    public function __construct(
        public ?int $id = null,
        public string $title = '',
    ) {}
}
