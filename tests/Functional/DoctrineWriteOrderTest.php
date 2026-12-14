<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use haddowg\JsonApiBundle\DataPersister\Doctrine\DoctrineDataPersister;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderShelf;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The write order over Doctrine: at the hook, the database still holds the rows as they
 * were and the shelf's collections their loaded snapshot, with each row's original data.
 * Shelf 1's picks hold books 1, 3 and 4 at positions 0 to 2.
 */
final class DoctrineWriteOrderTest extends WriteOrderConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return OrderDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        OrderFixtures::seed($this->entityManager());
    }

    protected function stored(): array
    {
        $connection = $this->entityManager()->getConnection();

        return [
            'items' => self::positions($connection->fetchAllAssociative("SELECT itemType || ':' || itemId AS member, position FROM ro_shelf_item WHERE shelf_id = 1 ORDER BY position")),
            'books' => self::positions($connection->fetchAllAssociative('SELECT id AS member, position FROM ro_book WHERE shelf_id = 1 ORDER BY position')),
            'picks' => self::positions($connection->fetchAllAssociative('SELECT book_id AS member, position FROM ro_pick WHERE shelf_id = 1 ORDER BY position')),
        ];
    }

    protected function snapshot(OrderShelf $shelf): array
    {
        $unitOfWork = $this->entityManager()->getUnitOfWork();
        $snapshot = [];
        foreach (['items' => $shelf->items, 'books' => $shelf->books] as $name => $collection) {
            self::assertInstanceOf(PersistentCollection::class, $collection);
            $positions = [];
            foreach ($collection->getSnapshot() as $row) {
                self::assertIsObject($row);
                $original = $unitOfWork->getOriginalEntityData($row);
                $type = $original['itemType'] ?? null;
                $id = $name === 'items' ? $original['itemId'] ?? null : $original['id'] ?? null;
                self::assertTrue(\is_scalar($id) && ($name !== 'items' || \is_string($type)));
                $member = $name === 'items' ? $type . ':' . $id : (string) $id;
                $position = $original['position'] ?? null;
                $positions[$member] = \is_int($position) ? $position : null;
            }
            \asort($positions);
            $snapshot[$name] = $positions;
        }

        return $snapshot;
    }

    protected function assertStoredAsBefore(array $expected, mixed $actual, string $message): void
    {
        self::assertIsArray($actual, $message);
        self::assertSame($expected, \array_intersect_key($actual, $expected), $message);
    }

    #[Test]
    #[Group('spec:crud-updating-relationships')]
    public function aPivotRelationsCommitHookSeesItsPositionsWrittenButNotYetStored(): void
    {
        $this->patchRelationship('picks', [['type' => 'books', 'id' => '4'], ['type' => 'books', 'id' => '1'], ['type' => 'books', 'id' => '3']]);

        $seen = $this->seenAt('commit:picks');
        $this->assertStoredAsBefore(['picks' => ['1' => 0, '3' => 1, '4' => 2]], $seen['stored'], 'storage');
        self::assertSame(['4' => 0, '1' => 1, '3' => 2], $this->stored()['picks']);
    }

    #[Test]
    #[Group('spec:crud-updating')]
    public function anUpdateHookSeesAPivotRelationsPositionsWrittenButNotYetStored(): void
    {
        $this->patchShelf(['picks' => ['data' => [['type' => 'books', 'id' => '4'], ['type' => 'books', 'id' => '1'], ['type' => 'books', 'id' => '3']]]]);

        $seen = $this->seenAt('update');
        $this->assertStoredAsBefore(['picks' => ['1' => 0, '3' => 1, '4' => 2]], $seen['stored'], 'storage');
        self::assertSame(['4' => 0, '1' => 1, '3' => 2], $this->stored()['picks']);
    }

    #[Test]
    public function aTransactionRefusesToCommitPositionsItNeverWrote(): void
    {
        $persister = static::getContainer()->get(DoctrineDataPersister::class);
        self::assertInstanceOf(DoctrineDataPersister::class, $persister);
        $shelf = $this->entityManager()->find(OrderShelf::class, 1);
        self::assertInstanceOf(OrderShelf::class, $shelf);
        $books = [];
        foreach ($shelf->books as $book) {
            $books['book-' . $book->id] = $book;
        }

        $persister->beginTransaction();
        try {
            $persister->writePositions($shelf, ['book-1' => 0, 'book-3' => 1, 'book-2' => 2, 'book-4' => 3], ['book-4' => 0, 'book-1' => 1, 'book-3' => 2, 'book-2' => 3], $books, 'position', flush: false);
            $this->expectException(\LogicException::class);
            $persister->commit();
        } finally {
            $persister->rollback();
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<array-key, int|null>
     */
    private static function positions(array $rows): array
    {
        $positions = [];
        foreach ($rows as $row) {
            $member = $row['member'] ?? null;
            $position = $row['position'] ?? null;
            self::assertTrue(\is_scalar($member));
            $positions[(string) $member] = \is_numeric($position) ? (int) $position : null;
        }

        return $positions;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
