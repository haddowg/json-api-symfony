<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CompositePivot;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\SortByField;

final class CvMixResource extends AbstractResource
{
    public static string $type = 'cv-mixes';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('name'),
            BelongsToMany::make('songs', 'cv-songs')
                ->through(CvCue::class)
                ->fields(Integer::make('position'))
                ->withFilters(Where::make('position', 'pivot.position'))
                ->withSorts(SortByField::make('position', 'pivot.position'))
                ->countable(),
            BelongsToMany::make('takes', 'cv-songs')
                ->through(CvTake::class)
                ->fields(Str::make('note'))
                ->countable(),
        ];
    }
}
