<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;

final class IrEpisodeResource extends AbstractResource
{
    public static string $type = 'episodes';

    public function fields(): array
    {
        return [
            Id::make()->uuid(),
            Str::make('title'),
            IrKernel::inverse('playlists', 'items')->countable()->withData(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('inPlaylist', 'playlists'),
            WhereDoesntHave::make('unlisted', 'playlists'),
            Where::make('playlistName', 'name')->through('playlists'),
        ];
    }
}
