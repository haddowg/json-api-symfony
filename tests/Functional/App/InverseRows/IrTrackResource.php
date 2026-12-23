<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiBundle\DataProvider\Doctrine\Filter\WhereHasMatching;

/**
 * Tracks and the playlists that hold them: lazily, with their linkage, by name, by cursor,
 * and hidden, for a filter alone.
 */
final class IrTrackResource extends AbstractResource
{
    public static string $type = 'tracks';

    public function fields(): array
    {
        $playlists = IrKernel::inverse('playlists', IrKernel::$variant === 'unknown-relation' ? 'nothing' : 'items')->countable();
        if (IrKernel::$queriesRows) {
            $playlists->withSorts(SortByField::make('curator', 'name')->through('pivot.addedBy'));
        }
        if (IrKernel::$variant === 'secured') {
            $playlists->security(read: 'object.id == 1');
        }
        $linked = IrKernel::inverse('linkedPlaylists', 'items')->withData();
        if (IrKernel::$variant === 'secured') {
            $linked->security(read: true);
        }

        return [
            Id::make()->numeric(),
            Str::make('title')->sortable(),
            BelongsTo::make('album', 'albums'),
            $playlists,
            $linked,
            IrKernel::inverse('namedPlaylists', 'items')->defaultSort(new SortDirective(SortByField::make('name'), true)),
            IrKernel::inverse('pagedPlaylists', 'items')->paginate(CursorPaginator::make()),
            IrKernel::inverse('internalPlaylists', 'items')->hidden(),
            ...IrKernel::$variant === 'servers' ? [
                BelongsToMany::make('crates', 'crates')->inverseOf('items')->countable()->withData(),
            ] : [],
            ...IrKernel::$variant === 'pivot-order' ? [
                IrKernel::inverse('orderedPlaylists', 'items')->defaultSort(new SortDirective(SortByField::make('position'), true)),
            ] : [],
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('inPlaylist', 'playlists'),
            WhereDoesntHave::make('unlisted', 'playlists'),
            Where::make('playlistName', 'name')->through('playlists'),
            WhereHas::make('internal', 'internalPlaylists'),
            WhereIdIn::make('playlists'),
            ...IrKernel::$variant === 'matching' ? [WhereHasMatching::using('matching', 'playlists', static function (): void {})] : [],
        ];
    }
}
