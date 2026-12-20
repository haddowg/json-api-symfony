<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Signals are only created, so nothing is served at `/cl-signals/{id}`.
 */
class ClSignalResource extends AbstractResource
{
    public static string $type = 'cl-signals';

    public function fields(): array
    {
        return [
            Id::make()->allowClientId(),
            Str::make('name'),
        ];
    }
}
