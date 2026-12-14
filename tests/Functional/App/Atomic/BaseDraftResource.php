<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Atomic;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * The `drafts` declaration both atomic kernels serve. Its persister is transactional, but
 * each concrete resource declares `atomic: false`, so a batch naming it is refused and the
 * OpenAPI document leaves it out of the batch's schemas.
 */
abstract class BaseDraftResource extends AbstractResource
{
    public static string $type = 'drafts';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title')->required(),
        ];
    }
}
