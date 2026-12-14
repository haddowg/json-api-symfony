<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderSkippedUpdateDoctrineTestKernel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A persister whose `update()` writes nothing the Doctrine persister holds still has its
 * relationship writes stored: the handler writes them after the update.
 */
final class DoctrineSkippedUpdateWriteOrderTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return OrderSkippedUpdateDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        OrderFixtures::seed($this->entityManager());
    }

    #[Test]
    #[Group('spec:crud-updating')]
    public function anUpdateStoresTheHeldWritesWhenThePersisterSkipsThem(): void
    {
        $response = $this->handle('https://example.test/shelves/1', 'PATCH', ['data' => [
            'type' => 'shelves',
            'id' => '1',
            'relationships' => [
                'shelvedBooks' => ['data' => [['type' => 'books', 'id' => '4'], ['type' => 'books', 'id' => '1'], ['type' => 'books', 'id' => '3'], ['type' => 'books', 'id' => '2']]],
                'items' => ['data' => [
                    ['type' => 'magazines', 'id' => '2', 'meta' => ['pivot' => ['rank' => 1]]],
                    ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 5]]],
                    ['type' => 'books', 'id' => '1', 'meta' => ['pivot' => ['rank' => 3]]],
                ]],
            ],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $connection = $this->entityManager()->getConnection();
        self::assertEquals([4, 1, 3, 2], $connection->fetchFirstColumn('SELECT id FROM ro_book WHERE shelf_id = 1 ORDER BY position'));
        self::assertSame(['magazines:2', 'books:3', 'books:1'], $connection->fetchFirstColumn("SELECT itemType || ':' || itemId FROM ro_shelf_item WHERE shelf_id = 1 ORDER BY position"));
    }

    #[Test]
    #[Group('spec:crud-updating-relationships')]
    public function aFillHookWriteStoresTheHeldPositionsWhenThePersisterSkipsThem(): void
    {
        $response = $this->handle('https://example.test/shelves/1/relationships/closureItems', 'PATCH', ['data' => [
            ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 1]]],
            ['type' => 'magazines', 'id' => '2'],
            ['type' => 'books', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame(['books:3', 'magazines:2', 'books:1'], $this->entityManager()->getConnection()->fetchFirstColumn("SELECT itemType || ':' || itemId FROM ro_shelf_item WHERE shelf_id = 1 ORDER BY position"));
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
