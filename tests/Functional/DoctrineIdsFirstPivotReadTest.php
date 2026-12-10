<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\QueryCountingDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A pivot relation's page picks its members with a query selecting the far id beside the
 * pivot values, then loads the far rows by id: on the related endpoint and in an include.
 */
final class DoctrineIdsFirstPivotReadTest extends JsonApiFunctionalTestCase
{
    use IdsFirstStatements;
    use SeedsDoctrinePivot;

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aPivotPageSelectsTheFarIdsThenLoadsTheirRows(): void
    {
        $statements = $this->statementsOf('/playlists/1/tracks?sort=-position&page[size]=2');

        $tracks = $this->selectsFrom($statements, 'track');
        self::assertCount(2, $tracks, \implode("\n", $statements));
        self::assertStringContainsString('playlist_track', $tracks[0]);
        self::assertSame(['id'], $this->selectedColumns($tracks[0], 'track'), $tracks[0]);
        self::assertStringContainsString(' IN (', $tracks[1]);
        self::assertContains('title', $this->selectedColumns($tracks[1], 'track'));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function anIncludedPivotRelationReadsTheFarIdsThenLoadsTheirRows(): void
    {
        $statements = $this->statementsOf('/playlists?include=tracks');

        // Each pivot relation whose linkage renders windows its members' ids, then loads
        // their rows.
        $tracks = $this->selectsFrom($statements, 'track');
        self::assertNotSame([], $tracks);
        foreach (\array_chunk($tracks, 2) as [$window, $load]) {
            self::assertStringContainsString('ROW_NUMBER()', $window);
            self::assertSame(['id'], $this->selectedColumns($this->innermost($window), 'track'), $window);
            self::assertContains('title', $this->selectedColumns($load, 'track'), $load);
        }
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aPivotReadKeepsOneAssociationRowPerMemberWithoutGrouping(): void
    {
        // Playlist 3 holds Intro twice. The page keeps the association row with the least
        // id per member instead of grouping, which strict engines refuse for the pivot
        // columns the query selects and orders by.
        $statements = $this->statementsOf('/playlists/3/tracks?sort=position');
        $tracks = $this->selectsFrom($statements, 'track');
        self::assertStringNotContainsString('GROUP BY', $tracks[0]);
        self::assertMatchesRegularExpression('/NOT EXISTS \(SELECT 1 AS \w+ FROM playlist_track (\w+) WHERE \1\.playlist_id IN \(\?\) AND \1\.track_id = (\w+)\.track_id AND \1\.id < \2\.id\)/', $tracks[0]);

        $document = $this->decode($this->handle('https://example.test/playlists/3/tracks?sort=position'));
        $data = $document['data'] ?? null;
        self::assertIsArray($data);
        $ids = \array_map(static fn(mixed $resource): string => \is_array($resource) && \is_string($resource['id'] ?? null) ? $resource['id'] : '', $data);
        self::assertSame($ids, \array_values(\array_unique($ids)), 'each member renders once');

        // The include batches and the linkage's pivot map keep one row the same way.
        foreach (['/playlists?include=tracks', '/playlists?include=tempoTracks', '/playlists', '/playlists/1/relationships/tracks'] as $path) {
            $pivotReads = \array_filter($this->selectsFrom($this->statementsOf($path), 'playlist_track'), static fn(string $sql): bool => \str_contains($sql, 'NOT EXISTS'));
            self::assertNotSame([], $pivotReads, $path);
            foreach ($pivotReads as $sql) {
                self::assertStringNotContainsString('GROUP BY', $sql, $path);
            }
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aPivotFilterTestsOnlyTheMembersLowestIdRow(): void
    {
        // Playlist 3 holds Intro at position 1, its lowest-id row, and again at position
        // 3. The filter reads the representative row, so position 3 matches no member.
        self::assertSame([], $this->trackIds('/playlists/3/tracks?filter[position]=3'));
        self::assertSame(['1'], $this->trackIds('/playlists/3/tracks?filter[position]=1'));
        self::assertSame(['2'], $this->trackIds('/playlists/3/tracks?filter[positionGte]=2'));
    }

    /**
     * @return list<string>
     */
    private function trackIds(string $path): array
    {
        $response = $this->handle('https://example.test' . $path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);

        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertIsString($resource['id'] ?? null);
            $ids[] = $resource['id'];
        }

        return $ids;
    }

    protected static function getKernelClass(): string
    {
        return QueryCountingDoctrineKernel::class;
    }

    /**
     * @return list<string>
     */
    private function statementsOf(string $path): array
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $logger->reset();

        $response = $this->handle('https://example.test' . $path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $logger->statements();
    }
}
