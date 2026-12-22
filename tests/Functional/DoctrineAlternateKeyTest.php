<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Test;

final class DoctrineAlternateKeyTest extends AlternateKeyConformanceTestCase
{
    use SeedsAlternateKeys;

    protected static function getKernelClass(): string
    {
        return AkDoctrineKernel::class;
    }

    #[Test]
    public function theFixtureKeepsPrimaryKeysApartFromIdentifiers(): void
    {
        $connection = $this->entityManager()->getConnection();
        self::assertSame(\strtoupper(AkFixtures::BIX), $connection->fetchOne('SELECT identifier FROM ak_artist WHERE id = 2'));
        self::assertEquals('2', $connection->fetchOne('SELECT subjectId FROM ak_play WHERE id = 2'));
    }

    #[Test]
    public function linkageReadsEachRelatedAlternateKeyTypeOncePerPage(): void
    {
        $statements = $this->statementsOf('/ak-albums');
        $artistReads = \array_values(\array_filter($statements, static fn(string $sql): bool => \str_contains($sql, 'from ak_artist ')));
        // The artist to-one's projection, and the features' window and its rows: no read
        // per target.
        // The artist to-one's projection and the windows of features and credited, each
        // reading the identifier: no artist row loads.
        self::assertCount(3, $artistReads, \implode("\n", $statements));
        foreach ($artistReads as $sql) {
            self::assertStringNotContainsString(' as name_', $sql, \implode("\n", $statements));
        }
        self::assertStringNotContainsString(' as name_', $artistReads[0]);

        // The album to-one, the subject pairs and the origin closure each project the albums'
        // identifiers once for the page, whatever its size, and no album row loads.
        $albumReads = static fn(array $statements): array => \array_values(\array_filter($statements, static fn(string $sql): bool => \str_contains($sql, 'from ak_album ')));
        $plays = $albumReads($this->statementsOf('/ak-plays'));
        self::assertCount(3, $plays, \implode("\n", $plays));
        foreach ($plays as $sql) {
            self::assertStringNotContainsString(' as title_', $sql);
        }
        self::assertCount(3, $albumReads($this->statementsOf('/ak-plays?filter[id]=1,2')));

        $one = $this->statementsOf('/ak-albums/' . AkFixtures::album(1));
        $six = $this->statementsOf('/ak-albums?filter[id]=' . \implode(',', \array_map(AkFixtures::album(...), [1, 2, 3, 4, 5, 6])));
        self::assertSame(
            \count(\array_filter($one, static fn(string $sql): bool => \str_contains($sql, 'ak_artist'))),
            \count(\array_filter($six, static fn(string $sql): bool => \str_contains($sql, 'ak_artist'))),
            "one album:\n" . \implode("\n", $one) . "\nsix albums:\n" . \implode("\n", $six),
        );
    }

    #[Test]
    public function theScopeHidesARowFromLookupsFiltersLinkageAndIncludes(): void
    {
        self::assertSame(404, $this->handle('/ak-artists/' . AkFixtures::HIDDEN)->getStatusCode());
        self::assertSame($this->sorted([AkFixtures::ADA, AkFixtures::CY]), $this->sorted($this->ids('/ak-artists?filter[id]=' . AkFixtures::ADA . ',' . AkFixtures::CY . ',' . AkFixtures::HIDDEN)));

        $third = $this->data('/ak-albums/' . AkFixtures::album(3));
        self::assertNull($this->linkage($third, 'artist'));
        self::assertSame([['type' => 'ak-artists', 'id' => AkFixtures::ADA]], $this->linkage($third, 'features'));
        self::assertNull($this->linkage($this->rows('/ak-albums')[AkFixtures::album(3)] ?? [], 'artist'));
        self::assertNull($this->document('/ak-albums/' . AkFixtures::album(3) . '/artist')['data'] ?? null);
        self::assertNotContains('ak-artists:' . AkFixtures::HIDDEN, $this->includedKeys($this->document('/ak-albums?include=artist,features')));

        // The stored pairs and link rows pointing at it render nothing.
        self::assertNull($this->linkage($this->rows('/ak-plays')['4'] ?? [], 'subject'));
        self::assertNull($this->linkage($this->rows('/ak-pins')['4'] ?? [], 'item'));
        self::assertSame(
            ['ak-albums:' . AkFixtures::album(1), 'ak-artists:' . AkFixtures::BIX],
            $this->sorted($this->keysOf($this->listLinkage($this->data('/ak-playlists/1'), 'entries'))),
        );
        self::assertSame([], $this->ids('/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=' . AkFixtures::HIDDEN));
    }

    #[Test]
    public function theScopeAdmitsADecodedAlternateKeyAPairStores(): void
    {
        self::assertSame(['6'], $this->ids('/ak-pins?filter[item][type]=ak-venues'));
        self::assertNull($this->linkage($this->rows('/ak-pins')['7'] ?? [], 'item'));
        self::assertSame(['7'], $this->ids('/ak-plays?filter[subject][type]=ak-venues'));
    }

    #[Test]
    public function aPivotLinkageLeavesOutAHiddenMemberAsItsRowsDo(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->getConnection()->executeStatement("INSERT INTO ak_credit (album_id, artist_id, role, since, weight) VALUES (1, 3, 'ghost', NULL, 9)");

        $linkageOnly = $this->listLinkage($this->data('/ak-albums/' . AkFixtures::album(1)), 'credited');
        $included = $this->listLinkage($this->data('/ak-albums/' . AkFixtures::album(1) . '?include=credited'), 'credited');
        self::assertNotContains(AkFixtures::HIDDEN, $this->idsOf($linkageOnly));
        self::assertSame(\json_encode($included), \json_encode($linkageOnly));
        self::assertNotContains(AkFixtures::HIDDEN, $this->ids('/ak-albums/' . AkFixtures::album(1) . '/credited'));
    }

    #[Test]
    public function aPairStoringAnAlternateKeyMatchesItsDecodedValueUnderTheScope(): void
    {
        // A pin naming the hidden venue renders nothing, and a type-only filter leaves it out.
        self::assertSame(['6'], $this->ids('/ak-pins?filter[item][type]=ak-venues'));
    }

    #[Test]
    public function aStoredPairNoRowHoldsIsAServerErrorAndAHiddenOneIsNot(): void
    {
        $this->assertDanglingPairsAreServerErrors();
    }

    #[Test]
    public function aWriteCannotLinkAHiddenRowAndAReplaceKeepsIt(): void
    {
        $response = $this->handle('/ak-albums', 'POST', ['data' => [
            'type' => 'ak-albums',
            'attributes' => ['title' => 'Nope'],
            'relationships' => ['artist' => ['data' => ['type' => 'ak-artists', 'id' => AkFixtures::HIDDEN]]],
        ]]);
        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());

        $third = '/ak-albums/' . AkFixtures::album(3);
        $response = $this->handle($third . '/relationships/features', 'PATCH', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::CY]]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame([AkFixtures::CY], $this->ids($third . '/relationships/features'));
        $features = $this->entityManager()->getConnection()->fetchFirstColumn('SELECT akartist_id FROM ak_album_feature WHERE akalbum_id = 3 ORDER BY akartist_id');
        self::assertEquals(['3', '4'], $features);
    }

    protected function assertStoredPair(string $table, int $row, string $column, int|string $primaryKey, string $wireId): void
    {
        self::assertEquals((string) $primaryKey, $this->entityManager()->getConnection()->fetchOne(\sprintf('SELECT %s FROM %s WHERE id = ?', $column, $table), [$row]));
    }

    protected function assertStoredEntries(int $playlist, array $entries): void
    {
        $rows = $this->entityManager()->getConnection()->fetchAllNumeric('SELECT entryType, entryId FROM ak_playlist_entry WHERE playlist_id = ? ORDER BY id', [$playlist]);
        self::assertSame(\array_map(static fn(array $entry): array => [$entry[0], $entry[1]], $entries), $rows);
    }

    /**
     * @return list<string>
     */
    private function statementsOf(string $path): array
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $logger->reset();
        $this->document($path);

        return \array_map('\\strtolower', $logger->statements());
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
