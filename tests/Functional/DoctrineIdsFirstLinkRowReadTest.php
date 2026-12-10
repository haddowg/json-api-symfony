<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderBook;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderMagazine;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderPick;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderShelf;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderShelfItem;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A page of a `MorphToMany` read through its link rows picks the rows with a query
 * selecting only their ids and the values its order reads, then loads them by id.
 */
final class DoctrineIdsFirstLinkRowReadTest extends JsonApiFunctionalTestCase
{
    use IdsFirstStatements;

    protected static function getKernelClass(): string
    {
        return OrderDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        // One flush per row keeps each generated id the fixture's.
        $shelves = [];
        foreach (OrderFixtures::SHELVES as $id => $name) {
            $entityManager->persist($shelves[$id] = new OrderShelf(name: $name));
            $entityManager->flush();
        }
        $books = [];
        foreach (OrderFixtures::BOOKS as $id => [$title, $year, $shelf, $position]) {
            $entityManager->persist($books[$id] = new OrderBook(title: $title, year: $year, shelf: $shelves[$shelf], position: $position));
            $entityManager->flush();
        }
        foreach (OrderFixtures::PICKS as $position => [$shelf, $book, $rank]) {
            $entityManager->persist(new OrderPick(shelf: $shelves[$shelf], book: $books[$book] ?? throw new \LogicException('No book ' . $book), rank: $rank, position: $position));
            $entityManager->flush();
        }
        foreach (OrderFixtures::MAGAZINES as $title) {
            $entityManager->persist(new OrderMagazine(title: $title));
            $entityManager->flush();
        }
        foreach (OrderFixtures::ITEMS as $position => [$shelf, $itemType, $itemId, $rank, $note]) {
            $entityManager->persist(new OrderShelfItem(shelf: $shelves[$shelf], itemType: $itemType, itemId: $itemId, rank: $rank, note: $note, position: $position));
            $entityManager->flush();
        }
        $entityManager->clear();
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aLinkRowPageSelectsOnlyIdsThenLoadsItsRows(): void
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $logger->reset();

        $response = $this->handle('https://example.test/shelves/1/relationships/items?page[number]=2&page[size]=2');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $rows = $this->selectsFrom($logger->statements(), 'ro_shelf_item');
        self::assertCount(2, $rows, \implode("\n", $logger->statements()));
        self::assertSame(['id'], $this->selectedColumns($rows[0], 'ro_shelf_item'), $rows[0]);
        self::assertStringContainsString('LIMIT', $rows[0]);
        self::assertStringContainsString(' IN (', $rows[1]);
        self::assertContains('itemType', $this->selectedColumns($rows[1], 'ro_shelf_item'), $rows[1]);
    }
}
