<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Test;

class DoctrineInverseLinkRowsTest extends InverseLinkRowsConformanceTestCase
{
    use SeedsInverseRows;

    protected static function getKernelClass(): string
    {
        return IrDoctrineKernel::class;
    }

    #[Test]
    public function pivotFiltersAndSortsReadOnlyTheRowTheOwnerIsListedWith(): void
    {
        // Playlist 1's other row is at position 9.
        self::assertSame(['1', '4'], $this->ids('/tracks/1/playlists?filter[minPosition]=2'));
        self::assertSame([], $this->ids('/tracks/1/playlists?filter[minPosition]=9'));
        self::assertSame(['2', '4', '1'], $this->ids('/tracks/1/playlists?sort=position'));
        self::assertSame(['1', '4', '2'], $this->ids('/tracks/1/relationships/playlists?sort=-position'));
        self::assertSame(['1', '2', '4'], $this->ids('/tracks/1/playlists?sort=curator,name'));

        $document = $this->read('/tracks?include=playlists&relatedQuery[playlists][filter][minPosition]=2&relatedQuery[playlists][sort]=-position&withCount=playlists');
        self::assertSame(['1', '4'], $this->idsIn($document, 'data', '0', 'relationships', 'playlists', 'data'));
        self::assertSame(2, $this->at($document, 'data', '0', 'relationships', 'playlists', 'meta', 'total'));
        $document = $this->read('/tracks?relatedQuery[playlists][filter][minPosition]=9&withCount=playlists');
        self::assertSame(0, $this->at($document, 'data', '0', 'relationships', 'playlists', 'meta', 'total'));
    }

    #[Test]
    public function aCursorPageWalksAPivotSort(): void
    {
        $first = $this->read('/tracks/1/pagedPlaylists?page[size]=2&sort=position');
        self::assertSame(['2', '4'], $this->idsIn($first));
        self::assertSame(['1'], $this->idsIn($this->read($this->href($first, 'next'))));
    }

    #[Test]
    public function aPageOfParentsCostsTheQueriesOfOne(): void
    {
        foreach (['/tracks', '/tracks?include=playlists', '/tracks?withCount=playlists', '/tracks?include=namedPlaylists', '/clips', '/clips?include=playlists', '/clips?withCount=playlists'] as $path) {
            $separator = \str_contains($path, '?') ? '&' : '?';
            $one = $this->rowReads($path . $separator . 'page[size]=1');
            $all = $this->rowReads($path);
            self::assertNotSame([], $all, $path);
            self::assertCount(\count($one), $all, $path . "\n" . \implode("\n", $all));
        }

        self::assertCount(1, $this->rowReads('/tracks?fields[tracks]=playlists&fields[playlists]=name&include=playlists'));
        self::assertCount(1, $this->rowReads('/tracks?fields[tracks]=playlists&withCount=playlists'));
        self::assertCount(1, $this->rowReads('/tracks?fields[tracks]=title&filter[inPlaylist]=1'));
    }

    /**
     * The statements `$path` runs over the link rows.
     *
     * @return list<string>
     */
    protected function rowReads(string $path): array
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $this->entityManager()->clear();
        $logger->reset();
        $this->read($path);

        return \array_values(\array_filter($logger->statements(), static fn(string $sql): bool => \str_contains($sql, 'ir_playlist_item')));
    }
}
