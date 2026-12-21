<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\NullSort;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Charts, whose songs and entries page by offset.
 */
class NsChartResource extends AbstractResource
{
    public static string $type = 'ns-charts';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('songs', 'ns-songs')->withData()->paginate(PagePaginator::make()),
            BelongsToMany::make('entries', 'ns-songs')
                ->through(NsEntry::class)
                ->withData()
                ->fields(Integer::make('position')->nullable()->sortable())
                ->paginate(PagePaginator::make()),
        ];
    }
}
