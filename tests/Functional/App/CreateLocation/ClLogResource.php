<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Logs are only listed, so nothing is served at `/cl-logs/{id}`.
 */
class ClLogResource extends AbstractResource
{
    public static string $type = 'cl-logs';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('note', 'cl-notes')->readOnly(),
        ];
    }
}
