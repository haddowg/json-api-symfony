<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PartitionablePaginatorInterface;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApiBundle\DataProvider\RelationCriteriaFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A relation inherits its related type's paginator without the partition keys, so a
 * related or relationship read never partitions.
 */
final class RelationPaginatorPartitionTest extends TestCase
{
    #[Test]
    public function anInheritedPaginatorDropsItsPartitionKeys(): void
    {
        $default = PagePaginator::make()->withDefaultPerPage(5)->partitionableBy('album');

        $paginator = RelationCriteriaFactory::resolvePaginator(HasMany::make('tracks', 'tracks')->build(), null, $default);

        self::assertInstanceOf(PartitionablePaginatorInterface::class, $paginator);
        self::assertSame([], $paginator->partitionKeys());
        self::assertSame(['album'], $default->partitionKeys());
    }
}
