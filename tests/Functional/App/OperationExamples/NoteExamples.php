<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\OperationExamples;

/**
 * The hand-written documents the `notes` overrides replace generated examples with.
 */
final class NoteExamples
{
    // `%` is literal text in every declared string and key.
    public const array FETCH_ONE = [
        'data' => ['type' => 'notes', 'id' => '42', 'attributes' => ['title' => 'Written by hand, 100%%']],
        'links' => ['self' => 'https://api.example.test/notes/42?page%5Bnumber%5D=2'],
        'meta' => ['%5Bnumber%5D' => '%5Bnumber%'],
    ];

    public const array CREATE_REQUEST = ['data' => ['type' => 'notes', 'attributes' => ['title' => 'Draft']]];

    public const array PIN_RESPONSE = ['meta' => ['pinned' => true, 'note' => '100%%']];
}
