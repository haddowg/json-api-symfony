<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Sort\SortByField;

/**
 * Albums, whose default-named id is stored in their `identifier` alternate key.
 */
class AkAlbumResource extends AbstractResource
{
    public static string $type = 'ak-albums';

    public function fields(): array
    {
        return [
            Id::make()->storedAs('identifier')->uuid()->allowClientId()->generated()->sortable(),
            Str::make('title'),
            BelongsTo::make('artist', 'ak-artists')->nullable(),
            BelongsTo::make('label', 'ak-labels')->nullable(),
            // A page cut by offset, which a window reads by identifier; artists page by cursor.
            BelongsToMany::make('features', 'ak-artists')->withData()->paginate(PagePaginator::make()),
            BelongsToMany::make('credited', 'ak-artists')
                ->through(AkCredit::class)
                ->withData()
                ->paginate(PagePaginator::make())
                ->fields(Str::make('role'), DateTime::make('since')->nullable(), Integer::make('weight')),
        ];
    }

    public function filters(): array
    {
        return [
            WhereIdIn::make(),
            WhereIdIn::make('artist'),
            WhereIdIn::make('features'),
            Where::make('artistName', 'name')->through('artist'),
        ];
    }

    public function sorts(): array
    {
        return [
            SortByField::make('title'),
            SortByField::make('artistName', 'name')->through('artist'),
            SortByField::make('artistId', 'id')->through('artist'),
        ];
    }
}
