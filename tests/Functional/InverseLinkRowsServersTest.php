<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrInMemoryKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * One inverse declaration served by two servers whose playlists declare `items`
 * differently, and types with no resource on either end of one.
 */
class InverseLinkRowsServersTest extends JsonApiFunctionalTestCase
{
    use ReadsDocuments;

    protected static function getKernelClass(): string
    {
        return IrInMemoryKernel::class;
    }

    protected function setUp(): void
    {
        IrKernel::$variant = 'servers';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        IrKernel::$variant = 'plain';
    }

    protected function afterBoot(): void
    {
        IrInMemoryKernel::reset();
    }

    #[Test]
    public function eachServerReadsTheRowsAsItsOwnForwardRelationDoes(): void
    {
        for ($round = 0; $round < 2; ++$round) {
            // The archive counts only rows stored as `song`, and shows their note.
            foreach (['/tracks/1/playlists', '/tracks/1/relationships/playlists'] as $path) {
                self::assertSame(['1' => ['position', 'addedAt', 'note', 'caption'], '2' => ['position', 'addedAt', 'note', 'caption'], '4' => ['position', 'addedAt', 'note', 'caption']], $this->pivotKeys($path), $path);
                self::assertSame(['1' => ['memo'], '2' => ['memo']], $this->pivotKeys('/archive' . $path), $path);
            }
        }

        self::assertSame(['1', '2'], \array_map(\strval(...), \array_keys($this->pivotKeys('/tracks?filter[inPlaylist]=1', false))));
        self::assertSame(['1'], \array_map(\strval(...), \array_keys($this->pivotKeys('/archive/tracks?filter[inPlaylist]=1', false))));
        self::assertSame([], $this->pivotKeys('/archive/tracks/2/playlists'));
    }

    #[Test]
    public function aMemberWithNoResourceListsItsOwners(): void
    {
        self::assertSame(['2'], \array_map(\strval(...), \array_keys($this->pivotKeys('/shows/1/playlists'))));
        self::assertSame(['2'], \array_map(\strval(...), \array_keys($this->pivotKeys('/shows/1/relationships/playlists'))));
        $shows = $this->decode($this->handle('/shows'));
        $rendered = [];
        foreach ($this->list($shows, 'data') as $show) {
            $rendered[] = \array_column($this->list($show, 'relationships', 'playlists', 'data'), 'id');
        }
        self::assertSame([['2'], []], $rendered);
    }

    #[Test]
    public function anOwnerWithNoResourceIsListed(): void
    {
        self::assertSame(['1' => ['depth'], '2' => ['depth']], $this->pivotKeys('/tracks/1/crates'));
        self::assertSame(['1' => ['depth']], $this->pivotKeys('/tracks/3/relationships/crates'));
        $linkage = $this->decode($this->handle('/tracks/1'));
        self::assertSame(
            [['type' => 'crates', 'id' => '1', 'meta' => ['pivot' => ['depth' => 4]]], ['type' => 'crates', 'id' => '2', 'meta' => ['pivot' => ['depth' => 6]]]],
            $this->at($linkage, 'data', 'relationships', 'crates', 'data'),
        );
    }

    /**
     * The members at `$path` by id, each with the names of its pivot fields.
     *
     * @return array<array-key, list<string>>
     */
    private function pivotKeys(string $path, bool $pivots = true): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);
        $keys = [];
        foreach ($data as $member) {
            self::assertIsArray($member);
            self::assertIsString($member['id'] ?? null);
            $meta = $member['meta'] ?? null;
            $pivot = \is_array($meta) ? $meta['pivot'] ?? null : null;
            self::assertSame($pivots, \is_array($pivot));
            $keys[$member['id']] = \array_map(\strval(...), \array_keys(\is_array($pivot) ? $pivot : []));
        }

        return $keys;
    }
}
