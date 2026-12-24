<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;

final class IrClipResource extends AbstractResource
{
    public static string $type = 'clips';

    public function fields(): array
    {
        return [
            Id::make()->encodeUsing(new IrClipEncoder()),
            Str::make('title'),
            IrKernel::inverse('playlists', 'items')->countable()->withData(),
        ];
    }

    public function pagination(?PaginatorInterface $serverDefault): ?PaginatorInterface
    {
        return IrKernel::$variant === 'encoded' ? PagePaginator::make()->withMaxPerPage(3000) : $serverDefault;
    }

    public function filters(): array
    {
        return [
            WhereHas::make('inPlaylist', 'playlists'),
            WhereDoesntHave::make('unlisted', 'playlists'),
            Where::make('playlistName', 'name')->through('playlists'),
            ...IrKernel::$variant === 'encoded' ? [Where::make('leadsTo', 'name')->through('playlists.leadClip.playlists')] : [],
        ];
    }
}
