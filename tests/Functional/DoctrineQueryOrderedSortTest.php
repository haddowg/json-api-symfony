<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql\KeysetDqlDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The cursor pages, included first pages and pivot pages of
 * {@see KeysetDqlConformanceTestCase}, ordered by
 * {@see \haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql\QueryTeamSort}, which
 * builds its own expressions with no sort arm registered. They order exactly as the arm
 * does. Offset pages order by the same expressions, a missing value last ascending and
 * first descending, and the id ascending on a tie.
 */
final class DoctrineQueryOrderedSortTest extends KeysetDqlConformanceTestCase
{
    use SeedsKeysetDqlTeams;

    private const array OFFSET_ORDERS = [
        'topScore' => ['6', '3', '1', '4', '2', '5'],
        '-topScore' => ['2', '5', '1', '4', '3', '6'],
        'tier' => ['1', '6', '2', '5', '3', '4'],
        '-tier' => ['3', '4', '2', '5', '1', '6'],
        'points' => ['6', '2', '1', '4', '5', '3'],
        '-points' => ['3', '5', '4', '1', '2', '6'],
        'label' => ['1', '2', '3', '4', '5', '6'],
        '-label' => ['6', '5', '4', '3', '2', '1'],
        // Points of 8 or more score 1, and the rest 0, a missing value included.
        '-strong,id' => ['4', '5', '1', '2', '3', '6'],
        'tier,-topScore' => ['1', '6', '2', '5', '4', '3'],
    ];

    /**
     * A numbered page orders a missing value as the largest, so it comes first by points
     * descending, where a sort arm leaves it where the engine puts it.
     */
    protected function renderedPages(): array
    {
        $pages = parent::renderedPages();
        $pages['/divisions/1']['pointedTeams'] = [['3', '5'], ['4', '1']];

        return $pages;
    }

    protected static function getKernelClass(): string
    {
        return KeysetDqlDoctrineTestKernel::class;
    }

    protected function setUp(): void
    {
        KeysetDqlDoctrineTestKernel::$variant = 'queryOrdered';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        static::ensureKernelShutdown();
        KeysetDqlDoctrineTestKernel::$variant = 'keyed';
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    #[Group('spec:fetching-sorting')]
    public function offsetPagesOrderByTheSameExpression(): void
    {
        foreach (self::OFFSET_ORDERS as $sort => $expected) {
            $ids = [];
            foreach ([1, 2, 3] as $number) {
                $document = $this->decode($this->ok('/divisions/1/pointedTeams?sort=' . $sort . '&page[number]=' . $number . '&page[size]=2'));
                \array_push($ids, ...self::idsOf($document['data'] ?? null));
            }

            self::assertSame($expected, $ids, $sort);
        }
    }

    #[Test]
    public function aRepeatableBindingItsOwnParametersPagesByOffset(): void
    {
        self::assertSame(
            self::idsOf($this->decode($this->ok('/divisions/1/pointedTeams?sort=-topScore&page[number]=1&page[size]=2'))['data'] ?? null),
            self::idsOf($this->decode($this->ok('/divisions/1/pointedTeams?sort=-scopedTop&page[number]=1&page[size]=2'))['data'] ?? null),
        );
    }

    #[Test]
    public function aRepeatableBindingItsOwnParametersPagesByCursor(): void
    {
        self::assertSame(
            self::idsOf($this->decode($this->ok('/teams?sort=-topScore&page[size]=2'))['data'] ?? null),
            self::idsOf($this->decode($this->ok('/teams?sort=-scopedTop&page[size]=2'))['data'] ?? null),
        );
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function anOffsetPageCountsPastAnExpressionsParameter(): void
    {
        $logger = $this->logger();
        $logger->reset();
        $document = $this->decode($this->ok('/divisions/1/countedTeams?sort=-strong,id&page[number]=1&page[size]=2'));

        self::assertSame(['4', '5'], self::idsOf($document['data'] ?? null));
        $meta = $document['meta'] ?? null;
        self::assertIsArray($meta);
        $page = $meta['page'] ?? null;
        self::assertIsArray($page);
        self::assertSame(6, $page['total'] ?? null, (string) \json_encode($meta));
        // The count drops the order, and with it the parameter only the order read.
        self::assertCount(1, \array_filter($logger->statements(), static fn(string $sql): bool => \str_contains($sql, 'COUNT(DISTINCT')));
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    #[Group('spec:fetching-sorting')]
    public function aPathExpressionPagesByCursor(): void
    {
        self::assertSame(['1', '2', '3', '4'], self::idsOf($this->decode($this->ok('/teams?sort=label&page[size]=4'))['data'] ?? null));
        self::assertSame(['6', '5', '4', '3'], self::idsOf($this->decode($this->ok('/teams?sort=-label&page[size]=4'))['data'] ?? null));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function numberedIncludesWindowTheExpressionInOneQuery(): void
    {
        $logger = $this->logger();
        $rendered = [
            // Through the join table and through the association entity.
            '/leagues/1?include=pointedTeams,pointedSlots' => ['pointedTeams', 'pointedSlots'],
            // Through the foreign key.
            '/divisions/1?include=pointedTeams' => ['pointedTeams'],
        ];
        foreach ($rendered as $path => $relations) {
            $logger->reset();
            $document = $this->decode($this->ok($path));
            $data = $document['data'] ?? null;
            self::assertIsArray($data);
            $relationships = $data['relationships'] ?? null;
            self::assertIsArray($relationships);
            foreach ($relations as $relation) {
                $linkage = $relationships[$relation] ?? null;
                self::assertIsArray($linkage);
                self::assertSame(['3', '5'], self::idsOf($linkage['data'] ?? null), $path . ' ' . $relation);
            }

            // One window per relation ordered by points, and no query per parent.
            $windows = \array_filter($logger->statements(), static fn(string $sql): bool => \str_contains($sql, 'ROW_NUMBER()') && \str_contains($sql, 'COALESCE('));
            self::assertCount(\count($relations), $windows, $path . "\n" . \implode("\n", $logger->statements()));
            self::assertSame([], \array_filter($logger->statements(), static fn(string $sql): bool => !\str_contains($sql, 'ROW_NUMBER()') && \str_contains($sql, 'ORDER BY')), $path);
        }
    }

    /**
     * @return list<string>
     */
    private static function idsOf(mixed $data): array
    {
        self::assertIsArray($data);
        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertIsString($resource['id'] ?? null);
            $ids[] = $resource['id'];
        }

        return $ids;
    }

    private function ok(string $path): \Symfony\Component\HttpFoundation\Response
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $response;
    }

    private function logger(): QueryCountingLogger
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);

        return $logger;
    }
}
