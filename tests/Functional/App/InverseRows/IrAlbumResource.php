<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereHas;

/**
 * Albums, whose filters cross the inverse after another relation.
 */
final class IrAlbumResource extends AbstractResource
{
    public static string $type = 'albums';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('title'),
            HasMany::make('tracks', 'tracks'),
        ];
    }

    public function filters(): array
    {
        return [
            Where::make('playlistName', 'name')->through('tracks.playlists'),
            WhereHas::make('listed', 'playlists')->through('tracks'),
        ];
    }
}
