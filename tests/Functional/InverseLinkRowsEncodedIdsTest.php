<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrInMemoryKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * A filter crossing an inverse relation finds the rows that store a member's wire id as
 * well as those that store its key, among more than two thousand encoded ids.
 */
class InverseLinkRowsEncodedIdsTest extends JsonApiFunctionalTestCase
{
    use ReadsDocuments;

    /** How many clips Alpha alone holds, by wire id. */
    private const int ALPHA_ONLY = 2000;

    protected static function getKernelClass(): string
    {
        return IrInMemoryKernel::class;
    }

    protected function setUp(): void
    {
        IrKernel::$variant = 'encoded';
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
    public function existenceMatchesEitherFormAndItsNegationIsTheRest(): void
    {
        $this->assertClips('filter[inPlaylist]=1', ['clip-1', 'clip-5', 'clip-6'], self::ALPHA_ONLY);
        $this->assertClips('filter[unlisted]=1', ['clip-2', 'clip-3', 'clip-4']);
        $this->assertClips('filter[inPlaylist]=1&filter[unlisted]=1', []);
    }

    #[Test]
    public function aPlaylistsFieldMatchesEitherForm(): void
    {
        $this->assertClips('filter[playlistName]=Alpha', ['clip-1'], self::ALPHA_ONLY);
        $this->assertClips('filter[playlistName]=Bravo', ['clip-1']);
        // Its other ids name no clip.
        $this->assertClips('filter[playlistName]=Delta', ['clip-5', 'clip-6']);
        $this->assertClips('filter[playlistName]=Covert', []);
        $this->assertClips('filter[playlistName]=None', []);
        $this->assertClips('filter[playlistName]=Alpha&filter[unlisted]=1', []);
    }

    #[Test]
    public function aHopInTheMiddleOfAPathMatchesEitherForm(): void
    {
        foreach (['Delta' => ['1'], 'Alpha' => ['4'], 'Bravo' => ['4'], 'Covert' => []] as $name => $playlists) {
            self::assertSame($playlists, $this->ids('/playlists?filter[leadPlaylist]=' . $name), $name);
        }
        // Bravo's lead clip is only in the hidden playlist.
        self::assertSame(['2'], $this->ids('/playlists?filter[leadUnlisted]=1'));
    }

    #[Test]
    public function twoInverseHopsEachNarrowTheirOwners(): void
    {
        // Alpha leads with clip 5, which Delta holds. So does the hidden playlist, with 6.
        $this->assertClips('filter[leadsTo]=Delta', ['clip-1'], self::ALPHA_ONLY);
        // Delta leads with clip 1, which Alpha and Bravo hold.
        $this->assertClips('filter[leadsTo]=Alpha', ['clip-5', 'clip-6']);
        $this->assertClips('filter[leadsTo]=Bravo', ['clip-5', 'clip-6']);
        // Bravo leads with clip 2, which only the hidden playlist holds.
        $this->assertClips('filter[leadsTo]=Covert', []);
    }

    #[Test]
    public function anEncodedAlternateKeyMatchesUnderEveryStoredType(): void
    {
        self::assertSame(['kcik', 'ba', 'olos'], $this->ids('/samples?filter[inPlaylist]=1'));
        self::assertSame(['tah'], $this->ids('/samples?filter[unlisted]=1'));
        self::assertSame(['kcik'], $this->ids('/samples?filter[playlistName]=Alpha'));
        self::assertSame(['ba'], $this->ids('/samples?filter[playlistName]=Bravo'));
        self::assertSame(['olos'], $this->ids('/samples?filter[playlistName]=Delta'));
    }

    /**
     * @param list<string> $first     the ids expected among the first six clips
     * @param int          $alphaOnly how many of the clips only Alpha holds are expected
     */
    private function assertClips(string $filter, array $first, int $alphaOnly = 0): void
    {
        $ids = $this->ids('/clips?fields[clips]=title&page[size]=3000&' . $filter);
        self::assertSame($first, \array_slice($ids, 0, \count($first)), $filter);
        $rest = \array_slice($ids, \count($first));
        self::assertCount($alphaOnly, $rest, $filter);
        self::assertSame($alphaOnly === 0 ? [] : ['clip-101', 'clip-2100'], $rest === [] ? [] : [$rest[0], $rest[\count($rest) - 1]], $filter);
    }

    /**
     * @return list<string>
     */
    protected function ids(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return \array_map(fn(mixed $member): string => $this->string($member, 'id'), $this->list($this->decode($response), 'data'));
    }
}
