<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * An inverse relation ordered by a pivot field lists its owners in that order everywhere
 * its linkage renders.
 */
final class DoctrineInverseLinkRowsPivotOrderTest extends JsonApiFunctionalTestCase
{
    use ReadsDocuments;
    use SeedsInverseRows;

    protected static function getKernelClass(): string
    {
        return IrDoctrineKernel::class;
    }

    protected function setUp(): void
    {
        IrKernel::$variant = 'pivot-order';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        IrKernel::$variant = 'plain';
    }

    #[Test]
    public function theDefaultOrderIsThePivotFields(): void
    {
        self::assertSame(['1', '4', '2'], $this->idsAt('/tracks/1/orderedPlaylists', 'data'));
        self::assertSame(['1', '4', '2'], $this->idsAt('/tracks/1/relationships/orderedPlaylists', 'data'));
        self::assertSame(['1', '4', '2'], $this->idsAt('/tracks/1?include=orderedPlaylists', 'data', 'relationships', 'orderedPlaylists', 'data'));
    }

    /**
     * @return list<string>
     */
    private function idsAt(string $path, string ...$member): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return \array_map(fn(mixed $item): string => $this->string($item, 'id'), $this->list($this->decode($response), ...$member));
    }
}
