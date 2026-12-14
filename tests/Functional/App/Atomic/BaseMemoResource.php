<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Atomic;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * The `memos` declaration both atomic kernels serve: a batch may write it, and it links to
 * the `drafts` a batch may not, so a batch can link to a type it can't write.
 */
abstract class BaseMemoResource extends AbstractResource
{
    public static string $type = 'memos';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title')->required(),
            BelongsTo::make('draft', 'drafts'),
        ];
    }
}
