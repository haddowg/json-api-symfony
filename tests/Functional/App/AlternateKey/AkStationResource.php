<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphMany;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Stations, whose id is their integer `number`.
 */
class AkStationResource extends AbstractResource
{
    public static string $type = 'ak-stations';

    public function fields(): array
    {
        return [
            Id::make('number')->numeric(),
            Str::make('name'),
            MorphMany::make('plays', 'ak-plays', 'subject')->withData(),
        ];
    }
}
