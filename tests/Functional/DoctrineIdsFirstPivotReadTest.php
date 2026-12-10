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
