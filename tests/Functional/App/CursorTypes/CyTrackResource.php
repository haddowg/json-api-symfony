<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Sort\SortByField;

final class CyTrackResource extends AbstractResource
{
    public static string $type = 'cy-tracks';

    public function fields(): array
    {
        return [Id::make()->uuid()];
    }

    public function sorts(): array
    {
        return \array_map(static fn(string $value): SortByField => SortByField::make($value), CyTrack::VALUES);
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return CursorPaginator::make();
    }
}
