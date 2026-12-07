<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\Partition\PartitionedArticleResource;
use haddowg\JsonApiBundle\Tests\Functional\App\Partition\PartitionTestKernel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A partitioned page served by the in-memory provider, counted per partition, with the
 * cap set through `json_api.pagination.max_partitions`.
 */
#[Group('spec:fetching-pagination')]
final class InMemoryPartitionedPagesTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return PartitionTestKernel::class;
    }

    protected function setUp(): void
    {
        PartitionedArticleResource::$key = 'category';
        parent::setUp();
    }

    #[Test]
    public function eachCategoryGetsACountedFirstPage(): void
    {
        $response = $this->handle('/articles?filter[category]=guides,news,events&page[partition]=category&sort=title');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $document = $this->decode($response);
        $data = $document['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(['3', '2', '4'], \array_column($data, 'id'));

        $meta = $document['meta'] ?? null;
        self::assertIsArray($meta);
        self::assertSame([
            'guides' => ['ids' => ['3'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 1, 'total' => 1, 'lastPage' => 1]],
            'news' => ['ids' => ['2', '4'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 2, 'total' => 3, 'lastPage' => 2]],
            'events' => ['ids' => [], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 0, 'total' => 0, 'lastPage' => 0]],
        ], $meta['partitions'] ?? null);
        self::assertArrayNotHasKey('total', $meta);
    }

    #[Test]
    public function theConfiguredCapRefusesMoreValues(): void
    {
        $response = $this->handle('/articles?filter[category]=guides,news,events,reviews&page[partition]=category');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);
        self::assertIsArray($errors[0] ?? null);
        self::assertSame('PAGE_PARTITION_LIMIT_EXCEEDED', $errors[0]['code'] ?? null);
    }
}
