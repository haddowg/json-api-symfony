<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * The `archive` server's playlists, whose `items` read one stored value per type and
 * another pivot field.
 */
final class IrArchivePlaylistResource extends AbstractResource
{
    public static string $type = 'playlists';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('name')->sortable(),
            MorphToMany::make('items', ['tracks', 'episodes', 'mixes', 'clips'])
                ->through(IrPlaylistItem::class)
                ->identifiedByRows(owner: 'playlist', type: 'itemType', id: 'itemId', typeMap: ['song' => 'tracks', 'episode' => 'episodes', 'mix' => 'mixes', 'clip' => 'clips'])
                ->fillUsing(static fn(mixed $playlist): mixed => $playlist)
                ->fields(Str::make('memo')->storedAs('note')),
            MorphToMany::make('samples', ['samples'])
                ->through(IrCrateEntry::class)
                ->identifiedByRows(owner: 'owner', type: 'kind', id: 'code', typeMap: ['sample' => 'samples'])
                ->fillUsing(static fn(mixed $playlist): mixed => $playlist)
                ->storesAlternateKeys(),
        ];
    }
}
