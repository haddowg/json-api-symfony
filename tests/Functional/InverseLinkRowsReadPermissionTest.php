<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrInMemoryKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * Who may read an inverse relation: its own `security(read:)`, checked against the track,
 * else the playlists type's list gate, as for any to-many.
 */
class InverseLinkRowsReadPermissionTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return IrInMemoryKernel::class;
    }

    protected function setUp(): void
    {
        IrKernel::$variant = 'secured';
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
    public function itsOwnPermissionIsCheckedAgainstTheTrack(): void
    {
        foreach (['/tracks/1/playlists', '/tracks/1/relationships/playlists'] as $path) {
            self::assertSame(200, $this->answers($path, 'user'), $path);
        }
        foreach (['/tracks/2/playlists', '/tracks/2/relationships/playlists'] as $path) {
            self::assertSame(403, $this->answers($path, 'user'), $path);
            self::assertSame(403, $this->answers($path, 'lister'), $path);
        }

        $tracks = $this->decode($this->as('/tracks?include=playlists', 'user'))['data'] ?? null;
        self::assertIsArray($tracks);
        self::assertArrayHasKey('data', $this->relationship($tracks[0], 'playlists'));
        self::assertArrayNotHasKey('data', $this->relationship($tracks[1], 'playlists'));
    }

    #[Test]
    public function withoutOneThePlaylistsListGateApplies(): void
    {
        self::assertSame(403, $this->answers('/tracks/1/namedPlaylists', 'user'));
        self::assertSame(200, $this->answers('/tracks/1/namedPlaylists', 'lister'));
        // A declared permission replaces the list gate.
        self::assertSame(200, $this->answers('/tracks/1/linkedPlaylists', 'user'));
    }

    #[Test]
    public function aFilterCrossingARefusedInverseIsRefused(): void
    {
        self::assertSame(403, $this->answers('/tracks?filter[internal]=1', 'user'));
        self::assertSame(200, $this->answers('/tracks?filter[internal]=1', 'lister'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function relationship(mixed $track, string $name): array
    {
        self::assertIsArray($track);
        self::assertIsArray($track['relationships'] ?? null);
        self::assertIsArray($track['relationships'][$name] ?? null);

        return $track['relationships'][$name];
    }

    private function answers(string $path, string $user): int
    {
        return $this->as($path, $user)->getStatusCode();
    }

    private function as(string $path, string $user): \Symfony\Component\HttpFoundation\Response
    {
        return $this->handle($path, extraServer: ['HTTP_AUTHORIZATION' => 'Bearer ' . $user]);
    }
}
