<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

final class CtSetResource extends AbstractResource
{
    public static string $type = 'ct-sets';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            BelongsToMany::make('tracks', 'ct-tracks')
                ->through(CtCue::class)
                ->fields(...\array_map(static fn(string $time): Str => Str::make('cue' . \ucfirst($time))->storedAs($time)->hidden()->build(), CtCue::TIMES))
                ->paginate(CursorPaginator::make()),
        ];
    }
}
