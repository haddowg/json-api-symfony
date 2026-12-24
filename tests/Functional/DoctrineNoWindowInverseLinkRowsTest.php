<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrNoWindowDoctrineKernel;

/**
 * {@see DoctrineInverseLinkRowsTest} with window functions off: an included page is read per
 * parent, as every windowed relation's is.
 */
final class DoctrineNoWindowInverseLinkRowsTest extends DoctrineInverseLinkRowsTest
{
    protected static function getKernelClass(): string
    {
        return IrNoWindowDoctrineKernel::class;
    }

    #[\Override]
    public function aPageOfParentsCostsTheQueriesOfOne(): void
    {
        self::assertCount(1, $this->rowReads('/tracks?fields[tracks]=playlists&withCount=playlists'));
        self::assertCount(1, $this->rowReads('/tracks?fields[tracks]=title&filter[inPlaylist]=1'));
    }
}
