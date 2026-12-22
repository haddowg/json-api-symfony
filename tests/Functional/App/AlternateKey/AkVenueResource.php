<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIdNotIn;

/**
 * Venues, whose id is an encoded form of their `code` alternate key.
 */
class AkVenueResource extends AbstractResource
{
    public static string $type = 'ak-venues';

    public function fields(): array
    {
        return [
            Id::make('code')->encodeUsing(new AkVenueCodeEncoder()),
            Str::make('name'),
            MorphMany::make('plays', 'ak-plays', 'subject')->withData(),
            MorphMany::make('pins', 'ak-pins', 'item')->withData(),
        ];
    }

    public function filters(): array
    {
        return [WhereIdIn::make(), WhereIdNotIn::make('notId')];
    }
}
