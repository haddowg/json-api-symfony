<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphMany;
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
            Id::make('identifier')->allowClientId()->sortable(),
            Str::make('name'),
            HasMany::make('albums', 'ak-albums')->readOnly()->withData(),
            MorphMany::make('plays', 'ak-plays', 'subject')->withData(),
            MorphMany::make('pins', 'ak-pins', 'item')->withData(),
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
        ];
    }

    public function pagination(?PaginatorInterface $serverDefault): ?PaginatorInterface
    {
        return CursorPaginator::make()->withDefaultSize(10);
    }
}
