<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrInMemoryKernel;
use PHPUnit\Framework\Attributes\Test;

final class InMemoryInverseLinkRowsTest extends InverseLinkRowsConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return IrInMemoryKernel::class;
    }

    protected function afterBoot(): void
    {
        IrInMemoryKernel::reset();
    }

    #[Test]
    public function pivotFiltersAndSortsStayUnrecognised(): void
    {
        foreach (['filter[minPosition]=2', 'sort=position', 'sort=curator'] as $query) {
            foreach (['/tracks/1/playlists', '/tracks/1/relationships/playlists'] as $path) {
                self::assertSame(400, $this->handle($path . '?' . $query)->getStatusCode(), $path . '?' . $query);
            }
        }
    }
}
