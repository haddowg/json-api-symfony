<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;

final class IeClipResource extends AbstractResource
{
    public static string $type = 'clips';

    public function fields(): array
    {
        return [
            Id::make()->encodeUsing(new IePrefixEncoder('clip-')),
            Str::make('title'),
            BelongsToMany::make('mixtapes', 'mixtapes')->inverseOf('items'),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('mixed', 'mixtapes'),
            WhereDoesntHave::make('unmixed', 'mixtapes'),
            Where::make('mixtapeName', 'name')->through('mixtapes'),
            Where::make('shelfName', 'name')->through('mixtapes.shelves'),
            WhereHas::make('shelved', 'shelves')->through('mixtapes'),
            WhereDoesntHave::make('onLooseMixtape', 'shelves')->through('mixtapes'),
        ];
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return PagePaginator::make()->withDefaultPerPage(10)->withCount();
    }
}
