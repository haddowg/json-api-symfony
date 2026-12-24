<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Sort\SortByField;

final class CtTrackResource extends AbstractResource
{
    public static string $type = 'ct-tracks';

    public function fields(): array
    {
        return [Id::make()->numeric()];
    }

    public function sorts(): array
    {
        return \array_map(static fn(string $time): SortByField => SortByField::make($time), CtTrack::TIMES);
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return CursorPaginator::make();
    }
}
