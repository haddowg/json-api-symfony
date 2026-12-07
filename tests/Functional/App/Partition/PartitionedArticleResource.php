<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Partition;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Operation\Operation;

/**
 * Articles whose collection partitions by {@see $key}: `category`, a list filter, or
 * `title`, a single-value filter the warm-up refuses.
 */
#[AsJsonApiResource(operations: [Operation::FetchCollection, Operation::FetchOne])]
final class PartitionedArticleResource extends AbstractResource
{
    public static string $type = 'articles';

    public static string $key = 'category';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            Str::make('category'),
        ];
    }

    public function filters(): array
    {
        return [
            WhereIn::make('category')->acceptsList(),
            Where::make('title'),
        ];
    }

    public function sorts(): array
    {
        return [SortByField::make('title')];
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return PagePaginator::make()->withDefaultPerPage(2)->withCount()->partitionableBy(self::$key);
    }
}
