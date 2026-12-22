<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Null sorts as the largest value on every page: last ascending and first descending, on
 * collections, related endpoints, windowed includes and pivot pages. Every linkage is cut
 * to its first page, so an include reads through the window. Asserted identically
 * on Doctrine with window functions on ({@see DoctrineNullSortTest}) and off
 * ({@see DoctrinePerParentNullSortTest}), and in memory ({@see InMemoryNullSortTest}).
 * The in-memory provider sorts no pivot rows, so {@see DoctrineNullSortTestCase} covers
 * pivot pages.
 */
#[Group('spec:fetching')]
abstract class NullSortConformanceTestCase extends JsonApiFunctionalTestCase
{
    protected const string QUERIES_ACCEPT = 'application/vnd.api+json;profile="' . RelationshipQueriesProfile::URI . '"';

    #[Test]
    public function aCollectionPutsNullLastAscendingAndFirstDescending(): void
    {
        self::assertSame(['s3', 's1', 's6', 's2', 's4', 's5', 's7'], $this->ids('/ns-songs?sort=rank'));
        self::assertSame(['s2', 's4', 's5', 's7', 's6', 's1', 's3'], $this->ids('/ns-songs?sort=-rank'));
        self::assertSame(['s3', 's1'], $this->ids('/ns-songs?sort=rank&page[size]=2&page[number]=1'));
        self::assertSame(['s2', 's4'], $this->ids('/ns-songs?sort=-rank&page[size]=2&page[number]=1'));
    }

    #[Test]
    public function aSortThroughARelationPutsAMissingRelationLast(): void
    {
        self::assertSame(['s1', 's2', 's3', 's4', 's5', 's6', 's7'], $this->ids('/ns-songs?sort=chartName'));
        self::assertSame(['s7', 's5', 's6', 's1', 's2', 's3', 's4'], $this->ids('/ns-songs?sort=-chartName'));
    }

    #[Test]
    public function aRelatedEndpointPutsNullLast(): void
    {
        self::assertSame(['s3', 's1', 's2', 's4'], $this->ids('/ns-charts/c1/songs?sort=rank'));
        self::assertSame(['s2', 's4', 's1', 's3'], $this->ids('/ns-charts/c1/songs?sort=-rank'));
    }

    #[Test]
    public function aWindowedIncludePutsNullLast(): void
    {
        foreach (['rank' => [['s3', 's1', 's2', 's4'], ['s6', 's5']], '-rank' => [['s2', 's4', 's1', 's3'], ['s5', 's6']]] as $sort => [$c1, $c2]) {
            $charts = $this->linkageByParent('/ns-charts?include=songs&relatedQuery[songs][sort]=' . $sort, 'songs');
            self::assertSame(['c1' => $c1, 'c2' => $c2], $charts, $sort);
        }
    }

    /**
     * @return list<string>
     */
    protected function ids(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);

        return \array_values(\array_map(static fn(mixed $row): string => \is_array($row) && \is_string($row['id'] ?? null) ? $row['id'] : '', $data));
    }

    /**
     * @return array<string, list<string>>
     */
    protected function linkageByParent(string $path, string $relation): array
    {
        $response = $this->handle($path, 'GET', null, ['HTTP_ACCEPT' => self::QUERIES_ACCEPT]);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);

        $byParent = [];
        foreach ($data as $row) {
            self::assertIsArray($row);
            $relationships = $row['relationships'] ?? null;
            self::assertIsArray($relationships);
            $relationship = $relationships[$relation] ?? null;
            self::assertIsArray($relationship);
            $linkage = $relationship['data'] ?? null;
            self::assertIsArray($linkage);
            $byParent[\is_string($row['id'] ?? null) ? $row['id'] : ''] = \array_values(\array_map(static fn(mixed $member): string => \is_array($member) && \is_string($member['id'] ?? null) ? $member['id'] : '', $linkage));
        }

        return $byParent;
    }
}
