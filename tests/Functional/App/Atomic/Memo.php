<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Atomic;

/**
 * The in-memory `memos` model: a type a batch may write that links to a draft.
 */
final class Memo
{
    public function __construct(
        public ?int $id = null,
        public string $title = '',
        public ?Draft $draft = null,
    ) {}
}
