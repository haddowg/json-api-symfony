<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Beacons serve every operation and render no self link.
 */
class ClBeaconResource extends AbstractResource
{
    public static string $type = 'cl-beacons';

    public function fields(): array
    {
        return [
            Id::make()->allowClientId(),
            Str::make('name'),
        ];
    }

    public function emitsSelfLink(): bool
    {
        return false;
    }
}
