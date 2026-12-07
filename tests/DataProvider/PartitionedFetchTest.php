<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\PartitionedWindow;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApiBundle\DataProvider\AbstractDataProvider;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\DataProvider\PartitionCriteria;
use haddowg\JsonApiBundle\DataProvider\PartitionedFetch;
use haddowg\JsonApiBundle\Tests\Functional\App\Article;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class PartitionedFetchTest extends TestCase
{
    #[Test]
    public function narrowingKeepsTheOtherFiltersAndTheInnerWindow(): void
    {
        $window = new OffsetWindow(0, 2);
        $criteria = PartitionCriteria::of(
            new CollectionCriteria(new QueryParameters([], [], ['title'], ['title' => 'Alpha,Bravo', 'slug' => 'a'], []), wantsCount: true),
            new PartitionedWindow('title', ['Alpha', 'Bravo'], $window),
        );

        $narrowed = $criteria->forValue('Bravo');

        self::assertSame(['title' => 'Bravo', 'slug' => 'a'], $narrowed->queryParameters->filter);
        self::assertSame(['title'], $narrowed->queryParameters->sort);
        self::assertSame($window, $narrowed->window);
        self::assertTrue($narrowed->wantsCount);
        self::assertSame($window, $criteria->criteria->window);
        self::assertSame('Alpha,Bravo', $criteria->criteria->queryParameters->filter['title']);
    }

    #[Test]
    public function aProviderWithoutTheInterfaceIsReadOncePerValueAndLogged(): void
    {
        $provider = new class extends AbstractDataProvider {
            /** @var list<mixed> */
            public array $reads = [];

            public function supports(string $type): bool
            {
                return true;
            }

            public function fetchOne(string $type, string $id): ?object
            {
                return null;
            }

            public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
            {
                $this->reads[] = $criteria->queryParameters->filter['title'] ?? null;

                return new CollectionResult([], total: 0);
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $debug = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'debug') {
                    $this->debug[] = (string) $message;
                }
            }
        };

        $result = PartitionedFetch::run($provider, 'articles', $this->criteria(['Alpha', 'Bravo']), $logger);

        self::assertSame(['Alpha', 'Bravo'], $provider->reads);
        self::assertSame(['Alpha', 'Bravo'], \array_map(strval(...), \array_keys($result->partitions)));
        self::assertCount(1, $logger->debug);
    }

    #[Test]
    public function theInMemoryProviderPagesAndCountsEachValue(): void
    {
        $provider = new InMemoryDataProvider('articles', [
            '1' => new Article(1, 'Alpha', 'a'),
            '2' => new Article(2, 'Bravo', 'b'),
            '3' => new Article(3, 'Alpha', 'c'),
        ]);

        $result = PartitionedFetch::run($provider, 'articles', $this->criteria(['Bravo', 'Alpha', 'Zulu'], new OffsetWindow(0, 1), wantsCount: true));

        self::assertSame(['2'], $this->ids($result->partition('Bravo')->items));
        self::assertSame(1, $result->partition('Bravo')->total);
        self::assertSame(['1'], $this->ids($result->partition('Alpha')->items));
        self::assertSame(2, $result->partition('Alpha')->total);
        self::assertSame([], $this->ids($result->partition('Zulu')->items));
        self::assertSame(0, $result->partition('Zulu')->total);
    }

    /**
     * @param non-empty-list<string> $values
     */
    private function criteria(array $values, ?OffsetWindow $window = null, bool $wantsCount = false): PartitionCriteria
    {
        return PartitionCriteria::of(
            new CollectionCriteria(
                new QueryParameters([], [], [], ['title' => \implode(',', $values)], []),
                filters: [WhereIn::make('title')->acceptsList()->build()],
                wantsCount: $wantsCount,
            ),
            new PartitionedWindow('title', $values, $window ?? new OffsetWindow(0, 10)),
        );
    }

    /**
     * @param iterable<object> $items
     *
     * @return list<string>
     */
    private function ids(iterable $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            self::assertInstanceOf(Article::class, $item);
            $ids[] = (string) $item->id;
        }

        return $ids;
    }
}
