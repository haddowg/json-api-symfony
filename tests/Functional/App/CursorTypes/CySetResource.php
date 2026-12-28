<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

final class CySetResource extends AbstractResource
{
    public static string $type = 'cy-sets';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            HasMany::make('tracks', 'cy-tracks')->paginate(CursorPaginator::make()->withDefaultSize(3)),
            BelongsToMany::make('cued', 'cy-tracks')
                ->through(CyCue::class)
                ->fields(...\array_map(static fn(string $value): Str => Str::make('cue' . \ucfirst($value))->storedAs($value)->hidden()->build(), CyCue::VALUES))
                ->paginate(CursorPaginator::make()->withDefaultSize(3)),
        ];
    }
}
