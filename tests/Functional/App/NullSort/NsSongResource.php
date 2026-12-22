<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\NullSort;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Sort\SortByField;

/**
 * Songs, ranked or not, sortable by their own rank and by their chart's name.
 */
class NsSongResource extends AbstractResource
{
    public static string $type = 'ns-songs';

    public function fields(): array
    {
        return [
            Id::make(),
            Integer::make('rank')->nullable(),
            BelongsTo::make('chart', 'ns-charts')->nullable(),
        ];
    }

    public function sorts(): array
    {
        return [
            SortByField::make('rank'),
            SortByField::make('chartName', 'name')->through('chart'),
        ];
    }
}
