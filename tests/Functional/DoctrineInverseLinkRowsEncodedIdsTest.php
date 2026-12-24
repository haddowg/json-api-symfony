<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Test;

final class DoctrineInverseLinkRowsEncodedIdsTest extends InverseLinkRowsEncodedIdsTest
{
    use SeedsInverseRows;

    protected static function getKernelClass(): string
    {
        return IrDoctrineKernel::class;
    }

    #[Test]
    public function onlyATypeWithAnEncoderReadsTheStoredIds(): void
    {
        self::assertCount(1, $this->lookups('/clips?filter[inPlaylist]=1'));
        self::assertCount(1, $this->lookups('/clips?filter[unlisted]=1'));
        self::assertCount(1, $this->lookups('/playlists?filter[leadPlaylist]=Delta'));
        self::assertCount(2, $this->lookups('/clips?filter[leadsTo]=Delta'));
        self::assertSame([], $this->lookups('/tracks?filter[inPlaylist]=1'));
        self::assertSame([], $this->lookups('/tracks?filter[unlisted]=1'));
        self::assertSame([], $this->lookups('/tracks?filter[playlistName]=Alpha'));
    }

    #[Test]
    public function aMemberWithNoAlternateKeyIsLinkedByNothing(): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->insert('ir_sample', ['id' => 9, 'code' => null, 'title' => 'Uncoded']);

        // Alpha holds kick by wire id, so the filter lists keys, which a null is not among.
        $sql = \implode("\n", $this->statements('/samples?filter[unlisted]=1'));
        self::assertMatchesRegularExpression('/WHERE NOT \(\(?EXISTS.* OR \(\w+\.code IS NOT NULL AND \w+\.code IN \(/', $sql);
        self::assertSame(['Hat', 'Uncoded'], $this->titles('/samples?filter[unlisted]=1'));
        self::assertNotContains('Uncoded', $this->titles('/samples?filter[inPlaylist]=1'));
    }

    /**
     * @return list<string>
     */
    private function titles(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return \array_map(fn(mixed $member): string => $this->string($member, 'attributes', 'title'), $this->list($this->decode($response), 'data'));
    }

    #[Test]
    public function anIdThatIsAMembersKeyIsNoOthersWireId(): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->insert('ir_sample', ['id' => 9, 'code' => 'ba', 'title' => 'Down']);

        // Bravo's row stores `ab`, one sample's code and what the other's encodes to.
        self::assertSame(['ba'], $this->ids('/samples?filter[playlistName]=Bravo'));
        self::assertSame(['tah', 'ab'], $this->ids('/samples?filter[unlisted]=1'));

        $connection->delete('ir_sample', ['code' => 'ab']);
        self::assertSame(['ab'], $this->ids('/samples?filter[playlistName]=Bravo'));
    }

    #[Test]
    public function rowsStoringKeysBindNothingMore(): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement("UPDATE ir_playlist_item SET itemId = REPLACE(itemId, 'clip-', '')");
        self::assertCount(1, $this->ids('/clips?filter[playlistName]=Bravo'));
        foreach (['/clips?filter[inPlaylist]=1', '/clips?filter[unlisted]=1', '/clips?filter[leadsTo]=Delta'] as $path) {
            foreach ($this->statements($path . '&page[size]=1&fields[clips]=title') as $sql) {
                self::assertLessThan(12, \substr_count($sql, '?'), $sql);
                self::assertStringNotContainsString(') OR i', $sql);
            }
        }
        self::assertCount(self::KEYED, $this->ids('/clips?filter[inPlaylist]=1&page[size]=3000&fields[clips]=title'));
        self::assertSame(['clip-2', 'clip-3', 'clip-4'], $this->ids('/clips?filter[unlisted]=1&fields[clips]=title'));
    }

    /** The clips a visible playlist holds. */
    private const int KEYED = 2003;

    /**
     * The statements `$path` runs to read stored ids.
     *
     * @return list<string>
     */
    private function lookups(string $path): array
    {
        return \array_values(\array_filter($this->statements($path . '&page[size]=1'), static fn(string $sql): bool => \str_starts_with($sql, 'SELECT DISTINCT')));
    }

    /**
     * @return list<string>
     */
    private function statements(string $path): array
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $this->entityManager()->clear();
        $logger->reset();
        $this->ids($path);

        return $logger->statements();
    }
}
