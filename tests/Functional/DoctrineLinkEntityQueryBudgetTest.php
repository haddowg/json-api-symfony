<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbAddress;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbBook;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbCountry;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbCover;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbPlacement;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbPublisher;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbReview;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbShelf;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LbSlot;
use haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget\LinkBudgetTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A relation read through a link entity costs the same number of queries however many
 * parents a page holds and however many rows link each of them, whether the link entity
 * is identified by its two associations or by a column of its own, as a plain join table
 * does. The related type reads a to-one for an attribute and renders a to-many's linkage,
 * and neither loads once per related row. Its entity also holds an inverse one-to-one and
 * a two-deep to-one chain it renders, which an extension fetch-joins on any query that
 * selects the entity alone: every query that hydrates a related row is one of those, so
 * none of the three loads per row either. Doctrine-only: it counts SQL.
 */
#[Group('spec:fetching-includes')]
final class DoctrineLinkEntityQueryBudgetTest extends JsonApiFunctionalTestCase
{
    private const int SHELVES = 18;

    protected static function getKernelClass(): string
    {
        return LinkBudgetTestKernel::class;
    }

    /**
     * Shelves 1 to 9 hold two books each and shelves 10 to 18 hold six, every book on
     * one shelf, with its own publisher, address, country and cover, and two reviews.
     */
    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $at = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $book = 0;
        $review = 0;
        for ($id = 1; $id <= self::SHELVES; ++$id) {
            $shelf = new LbShelf($id, 'shelf ' . $id);
            $entityManager->persist($shelf);
            for ($link = 0; $link < self::links($id); ++$link) {
                $publisher = new LbPublisher(++$book, 'publisher ' . $book);
                $country = new LbCountry($book, 'country ' . $book);
                $member = new LbBook($book, 'book ' . $book, $publisher);
                $member->address = new LbAddress($book, 'city ' . $book, $country);
                $entityManager->persist($publisher);
                $entityManager->persist($country);
                $entityManager->persist($member->address);
                $entityManager->persist($member);
                $entityManager->persist(new LbCover($book, $member));
                $entityManager->persist(new LbReview(++$review, $member));
                $entityManager->persist(new LbReview(++$review, $member));
                $entityManager->persist(new LbPlacement($shelf, $member, $at));
                $entityManager->persist(new LbSlot($shelf, $member, $at));
                $shelf->plainBooks->add($member);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function relations(): iterable
    {
        yield 'a link entity identified by its two associations' => ['books'];
        yield 'a link entity with an id of its own' => ['slotBooks'];
        yield 'a plain join table' => ['plainBooks'];
    }

    #[Test]
    #[DataProvider('relations')]
    public function aPageOfParentsCostsTheSameHoweverManyRowsLinkThem(string $relation): void
    {
        foreach (['', '&include=' . $relation] as $include) {
            $query = '?fields[lb-shelves]=' . $relation . $include . '&page[size]=';

            // Three shelves of two books, three of six, nine of two.
            $few = $this->statements('/lb-shelves' . $query . '3&page[number]=1', $fewDocument);
            $moreRows = $this->statements('/lb-shelves' . $query . '3&page[number]=4', $moreRowsDocument);
            $moreParents = $this->statements('/lb-shelves' . $query . '9&page[number]=1', $moreParentsDocument);

            self::assertSame(6, self::linked($fewDocument, $relation));
            self::assertSame(18, self::linked($moreRowsDocument, $relation));
            self::assertSame(18, self::linked($moreParentsDocument, $relation));
            if ($include !== '') {
                self::assertCount(6, self::included($fewDocument, 'lb-books'));
                self::assertCount(18, self::included($moreRowsDocument, 'lb-books'));
                self::assertCount(18, self::included($moreParentsDocument, 'lb-books'));
            }

            self::assertCount(\count($few), $moreRows, self::report($relation . $include, $moreRows));
            self::assertCount(\count($few), $moreParents, self::report($relation . $include, $moreParents));
            self::assertNoSingleRowRead($moreRows);
            self::assertNoSingleRowRead($moreParents);
        }
    }

    #[Test]
    #[DataProvider('relations')]
    public function oneParentCostsTheSameHoweverManyRowsLinkIt(string $relation): void
    {
        $paths = [
            '/lb-shelves/%d?fields[lb-shelves]=' . $relation . '&include=' . $relation,
            '/lb-shelves/%d/' . $relation,
            '/lb-shelves/%d/relationships/' . $relation,
        ];

        foreach ($paths as $path) {
            $two = $this->statements(\sprintf($path, 1), $twoDocument);
            $six = $this->statements(\sprintf($path, 10), $sixDocument);

            self::assertCount(2, self::members($twoDocument, $relation), $path);
            self::assertCount(6, self::members($sixDocument, $relation), $path);
            self::assertCount(\count($two), $six, self::report($path, $six));
            // The parent itself is the one row read by its id.
            self::assertNoSingleRowRead(\array_values(\array_filter($six, static fn(string $sql): bool => !\str_contains($sql, 'FROM lb_storage '))));
        }
    }

    #[Test]
    #[DataProvider('relations')]
    public function aLinkedRowRendersAsItsOwnEndpointDoes(string $relation): void
    {
        $this->statements('/lb-shelves/10?fields[lb-shelves]=' . $relation . '&include=' . $relation, $document);
        $this->statements('/lb-books/19', $book);

        $included = self::included($document, 'lb-books');
        self::assertCount(6, $included);
        $first = $included[0];
        self::assertIsArray($first);
        // A member read through a link entity also carries its row's fields.
        unset($first['meta']);
        self::assertSame($book['data'] ?? null, $first);
    }

    /**
     * @param list<string> $statements
     */
    private static function assertNoSingleRowRead(array $statements): void
    {
        $single = \array_filter($statements, static fn(string $sql): bool => \preg_match('/\b\w+ = \?/', $sql) === 1);
        self::assertSame([], \array_values($single), 'no query reads the rows of one parent or one related row');
    }

    /**
     * The primary resource's linkage for `$relation`, or the primary data of a related or
     * relationship endpoint.
     *
     * @param array<array-key, mixed>|null $document
     *
     * @return list<mixed>
     */
    private static function members(?array $document, string $relation): array
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);
        if (\array_is_list($data)) {
            return $data;
        }

        $relationships = $data['relationships'] ?? null;
        self::assertIsArray($relationships);
        $relationship = $relationships[$relation] ?? null;
        self::assertIsArray($relationship);
        $linkage = $relationship['data'] ?? null;
        self::assertIsArray($linkage);

        return \array_values($linkage);
    }

    /**
     * How many identifiers the page's resources render for `$relation`.
     *
     * @param array<array-key, mixed>|null $document
     */
    private static function linked(?array $document, string $relation): int
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);

        $linked = 0;
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            $linked += \count(self::members(['data' => $resource], $relation));
        }

        return $linked;
    }

    /**
     * @param array<array-key, mixed>|null $document
     *
     * @return list<mixed>
     */
    private static function included(?array $document, string $type): array
    {
        $included = $document['included'] ?? null;
        self::assertIsArray($included);

        return \array_values(\array_filter($included, static fn(mixed $resource): bool => \is_array($resource) && ($resource['type'] ?? null) === $type));
    }

    /**
     * @param list<string> $statements
     */
    private static function report(string $read, array $statements): string
    {
        return \sprintf("%s ran %d queries:\n%s", $read, \count($statements), \implode("\n", $statements));
    }

    private static function links(int $shelf): int
    {
        return $shelf <= 9 ? 2 : 6;
    }

    /**
     * @param array<array-key, mixed>|null $document set to the decoded response
     *
     * @return list<string>
     */
    private function statements(string $path, ?array &$document = null): array
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        // Each read starts with nothing loaded, as a request does.
        $entityManager->clear();
        $logger->reset();

        $response = $this->handle('https://example.test' . $path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $decoded = \json_decode((string) $response->getContent(), true);
        $document = \is_array($decoded) ? $decoded : null;

        return $logger->statements();
    }
}
