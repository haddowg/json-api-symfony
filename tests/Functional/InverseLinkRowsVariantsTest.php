<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrInMemoryKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * With `reject_read_only_relationships` on, a document that sends an inverse relation is
 * refused as for any read-only one.
 */
class InverseLinkRowsVariantsTest extends JsonApiFunctionalTestCase
{
    use ReadsDocuments;

    protected static function getKernelClass(): string
    {
        return IrInMemoryKernel::class;
    }

    protected static function variant(): string
    {
        return 'rejecting';
    }

    protected function setUp(): void
    {
        IrKernel::$variant = static::variant();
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
    public function aBodyThatSendsItIsRefused(): void
    {
        $data = ['type' => 'tracks', 'attributes' => ['title' => 'New'], 'relationships' => ['playlists' => ['data' => [['type' => 'playlists', 'id' => '2']]]]];
        foreach ([['/tracks', 'POST', $data], ['/tracks/2', 'PATCH', ['id' => '2'] + $data]] as [$path, $method, $resource]) {
            $response = $this->handle($path, $method, ['data' => $resource]);
            self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
            $error = $this->at($this->decode($response), 'errors', '0');
            self::assertSame('RELATIONSHIP_WRITE_PROHIBITED', $this->string($error, 'code'));
            self::assertSame('/data/relationships/playlists', $this->string($error, 'source', 'pointer'));
        }
    }
}
