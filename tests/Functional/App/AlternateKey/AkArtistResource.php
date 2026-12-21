<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIdNotIn;
use haddowg\JsonApi\Resource\Sort\SortByField;

/**
 * Artists, whose id is their `identifier` alternate key.
 */
class AkArtistResource extends AbstractResource
{
    public static string $type = 'ak-artists';

    public function fields(): array
    {
        return [
            Id::make('identifier')->allowClientId(),
            Str::make('name'),
            HasMany::make('albums', 'ak-albums')->readOnly()->withData(),
            HasMany::make('reviews', 'ak-reviews', 'artistId')->withData()->countable(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereIdIn::make(),
            WhereIdNotIn::make('notId'),
            Where::make('name'),
        ];
    }

    public function sorts(): array
    {
        return [
            SortByField::make('name'),
            // The id sort names the column its Id reads.
            SortByField::make('id', 'identifier'),
        ];
    }
}
