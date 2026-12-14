<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderBook;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderShelf;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderShelfItem;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\OrderWriteWatcher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The hooks that run after a write applies its relationships see the members it wrote,
 * while storage still holds the rows as they were: nothing reaches it until the hooks
 * have run. Shelf 1's link rows hold books 1, magazines 1, books 2 and magazines 2 at
 * positions 0 to 3, and its books 1, 3, 2 and 4 the same positions.
 *
 * Each kernel says what storage and the loaded snapshot hold at the hook; the in-memory
 * store keeps no copy apart from the models, so it reports neither.
 */
abstract class WriteOrderConformanceTestCase extends JsonApiFunctionalTestCase
{
    protected const string BASE_URI = 'https://example.test';

    protected const array STORED_ITEMS = ['books:1' => 0, 'magazines:1' => 1, 'books:2' => 2, 'magazines:2' => 3];

    protected const array STORED_BOOKS = ['1' => 0, '3' => 1, '2' => 2, '4' => 3];

    protected function setUp(): void
    {
        OrderWriteWatcher::reset();
        parent::setUp();
        OrderWriteWatcher::$reader = fn(OrderShelf $shelf): array => [
            'items' => self::itemPositions($shelf->items->toArray()),
            'books' => self::bookPositions($shelf->books->toArray()),
            'stored' => $this->stored(),
            'snapshot' => $this->snapshot($shelf),
        ];
    }

    protected function tearDown(): void
    {
        OrderWriteWatcher::reset();
        parent::tearDown();
    }

    /**
     * What storage holds for shelf 1 at the hook, as `items` and `books` (and `picks` where
     * the kernel serves them), each `key => position` in position order; `null` when the
     * store keeps nothing apart from the models.
     *
     * @return array<string, array<array-key, int|null>>|null
     */
    abstract protected function stored(): ?array;

    /**
     * The members and positions the shelf's collections were loaded with, as `items` and
     * `books`; `null` when the collections keep no snapshot.
     *
     * @return array<string, array<array-key, int|null>>|null
     */
    abstract protected function snapshot(OrderShelf $shelf): ?array;

    /**
     * @param array<string, array<array-key, int|null>> $expected
     */
    abstract protected function assertStoredAsBefore(array $expected, mixed $actual, string $message): void;

    #[Test]
    #[Group('spec:crud-updating')]
    public function anUpdateHookSeesLinkRowsWrittenButNotYetStored(): void
    {
        // Deletes magazines 1 and books 2, moves magazines 2 and books 1, and inserts books
        // 3 at the position magazines 1 leaves.
        $this->patchShelf(['items' => ['data' => [
            ['type' => 'magazines', 'id' => '2', 'meta' => ['pivot' => ['rank' => 1]]],
            ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 5]]],
            ['type' => 'books', 'id' => '1', 'meta' => ['pivot' => ['rank' => 3]]],
        ]]]);

        $seen = $this->seenAt('update');
        self::assertSame(['magazines:2' => 0, 'books:3' => 1, 'books:1' => 2], $seen['items']);
        $this->assertStoredAsBefore(['items' => self::STORED_ITEMS], $seen['stored'], 'storage');
        $this->assertStoredAsBefore(['items' => self::STORED_ITEMS], $seen['snapshot'], 'snapshot');

        self::assertSame(['magazines:2', 'books:3', 'books:1'], $this->members('/shelves/1/relationships/items?sort=position'));
    }

    #[Test]
    #[Group('spec:crud-updating')]
    public function anUpdateHookSeesAReorderWrittenButNotYetStored(): void
    {
        $this->patchShelf(['shelvedBooks' => ['data' => [
            ['type' => 'books', 'id' => '4'],
            ['type' => 'books', 'id' => '1'],
            ['type' => 'books', 'id' => '3'],
            ['type' => 'books', 'id' => '2'],
        ]]]);

        $seen = $this->seenAt('update');
        self::assertSame(['4' => 0, '1' => 1, '3' => 2, '2' => 3], $seen['books']);
        $this->assertStoredAsBefore(['books' => self::STORED_BOOKS], $seen['stored'], 'storage');
        $this->assertStoredAsBefore(['books' => self::STORED_BOOKS], $seen['snapshot'], 'snapshot');

        self::assertSame(['4', '1', '3', '2'], $this->ids('/shelves/1/relationships/shelvedBooks'));
    }

    #[Test]
    #[Group('spec:crud-updating')]
    public function anUpdateHookSeesAFillHooksPositionsWrittenButNotYetStored(): void
    {
        $this->patchShelf(['closureItems' => ['data' => [
            ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 1]]],
            ['type' => 'magazines', 'id' => '2'],
            ['type' => 'books', 'id' => '1'],
        ]]]);

        $seen = $this->seenAt('update');
        self::assertSame(['books:3' => 0, 'magazines:2' => 1, 'books:1' => 2], $seen['items']);
        $this->assertStoredAsBefore(['items' => self::STORED_ITEMS], $seen['stored'], 'storage');
        $this->assertStoredAsBefore(['items' => self::STORED_ITEMS], $seen['snapshot'], 'snapshot');

        self::assertSame(['books:3', 'magazines:2', 'books:1'], $this->members('/shelves/1/relationships/items?sort=position'));
    }

    #[Test]
    #[Group('spec:crud-updating-relationships')]
    public function theRelationshipEndpointsCommitHookSeesLinkRowsWrittenButNotYetStored(): void
    {
        $this->patchRelationship('items', [
            ['type' => 'magazines', 'id' => '2', 'meta' => ['pivot' => ['rank' => 1]]],
            ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 5]]],
            ['type' => 'books', 'id' => '1', 'meta' => ['pivot' => ['rank' => 3]]],
        ]);

        $seen = $this->seenAt('commit:items');
        self::assertSame(['magazines:2' => 0, 'books:3' => 1, 'books:1' => 2], $seen['items']);
        $this->assertStoredAsBefore(['items' => self::STORED_ITEMS], $seen['stored'], 'storage');
        $this->assertStoredAsBefore(['items' => self::STORED_ITEMS], $seen['snapshot'], 'snapshot');

        self::assertSame(['magazines:2', 'books:3', 'books:1'], $this->members('/shelves/1/relationships/items?sort=position'));
    }

    #[Test]
    #[Group('spec:crud-updating-relationships')]
    public function theRelationshipEndpointsCommitHookSeesAReorderWrittenButNotYetStored(): void
    {
        $this->patchRelationship('shelvedBooks', [
            ['type' => 'books', 'id' => '4'],
            ['type' => 'books', 'id' => '1'],
            ['type' => 'books', 'id' => '3'],
            ['type' => 'books', 'id' => '2'],
        ]);

        $seen = $this->seenAt('commit:shelvedBooks');
        self::assertSame(['4' => 0, '1' => 1, '3' => 2, '2' => 3], $seen['books']);
        $this->assertStoredAsBefore(['books' => self::STORED_BOOKS], $seen['stored'], 'storage');
        $this->assertStoredAsBefore(['books' => self::STORED_BOOKS], $seen['snapshot'], 'snapshot');

        self::assertSame(['4', '1', '3', '2'], $this->ids('/shelves/1/relationships/shelvedBooks'));
    }

    #[Test]
    #[Group('spec:crud-updating-relationships')]
    public function theRelationshipEndpointsCommitHookSeesAFillHooksPositionsWrittenButNotYetStored(): void
    {
        $this->patchRelationship('closureItems', [
            ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 1]]],
            ['type' => 'magazines', 'id' => '2'],
            ['type' => 'books', 'id' => '1'],
        ]);

        $seen = $this->seenAt('commit:closureItems');
        self::assertSame(['books:3' => 0, 'magazines:2' => 1, 'books:1' => 2], $seen['items']);
        $this->assertStoredAsBefore(['items' => self::STORED_ITEMS], $seen['stored'], 'storage');
        $this->assertStoredAsBefore(['items' => self::STORED_ITEMS], $seen['snapshot'], 'snapshot');

        self::assertSame(['books:3', 'magazines:2', 'books:1'], $this->members('/shelves/1/relationships/items?sort=position'));
    }

    #[Test]
    #[Group('spec:crud-updating-relationships')]
    public function aNewRowTakesThePositionOfARowThatMovesOn(): void
    {
        // Books 3 goes in at position 0, which books 1 holds until it moves to 1, and every
        // other row moves up one, under the shelf and position unique key.
        $this->patchRelationship('items', [
            ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 5]]],
            ['type' => 'books', 'id' => '1', 'meta' => ['pivot' => ['rank' => 3]]],
            ['type' => 'magazines', 'id' => '1', 'meta' => ['pivot' => ['rank' => 1]]],
            ['type' => 'books', 'id' => '2', 'meta' => ['pivot' => ['rank' => 2]]],
            ['type' => 'magazines', 'id' => '2', 'meta' => ['pivot' => ['rank' => 4]]],
        ]);

        self::assertSame(['books:3', 'books:1', 'magazines:1', 'books:2', 'magazines:2'], $this->members('/shelves/1/relationships/items?sort=position'));
    }

    #[Test]
    #[Group('spec:crud-updating')]
    public function aRefusedWriteLeavesNoPositionsForTheNextOne(): void
    {
        OrderWriteWatcher::$refuse = true;
        $response = $this->handle(self::BASE_URI . '/shelves/1', 'PATCH', ['data' => [
            'type' => 'shelves',
            'id' => '1',
            'relationships' => ['items' => ['data' => [
                ['type' => 'magazines', 'id' => '2', 'meta' => ['pivot' => ['rank' => 1]]],
                ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 5]]],
            ]]],
        ]]);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['books:1', 'magazines:1', 'books:2', 'magazines:2'], $this->members('/shelves/1/relationships/items?sort=position'));

        $this->patchRelationship('shelvedBooks', [['type' => 'books', 'id' => '2'], ['type' => 'books', 'id' => '1']]);

        self::assertSame(['books:1', 'magazines:1', 'books:2', 'magazines:2'], $this->members('/shelves/1/relationships/items?sort=position'));
        self::assertSame(['2', '1'], $this->ids('/shelves/1/relationships/shelvedBooks'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aLaterOperationInABatchReadsTheLinkRowsAnEarlierOneWrote(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'shelves', 'id' => '1', 'relationship' => 'items'], 'data' => [
                ['type' => 'magazines', 'id' => '2', 'meta' => ['pivot' => ['rank' => 1]]],
                ['type' => 'books', 'id' => '3', 'meta' => ['pivot' => ['rank' => 5]]],
                ['type' => 'books', 'id' => '1', 'meta' => ['pivot' => ['rank' => 3]]],
            ]],
            ['op' => 'update', 'ref' => ['type' => 'shelves', 'id' => '1'], 'data' => ['type' => 'shelves', 'id' => '1', 'attributes' => ['name' => 'Renamed']]],
        ]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());

        // The second operation's hook reads what the first wrote.
        $seen = $this->seenAt('update');
        self::assertSame(['magazines:2' => 0, 'books:3' => 1, 'books:1' => 2], $seen['items']);
        $this->assertStoredAsBefore(['items' => ['magazines:2' => 0, 'books:3' => 1, 'books:1' => 2]], $seen['stored'], 'storage');

        self::assertSame(['magazines:2', 'books:3', 'books:1'], $this->members('/shelves/1/relationships/items?sort=position'));
    }

    /**
     * @param array<string, mixed> $relationships
     */
    protected function patchShelf(array $relationships): void
    {
        $response = $this->handle(self::BASE_URI . '/shelves/1', 'PATCH', ['data' => [
            'type' => 'shelves',
            'id' => '1',
            'relationships' => $relationships,
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @param list<array<string, mixed>> $data
     */
    protected function patchRelationship(string $relationship, array $data): void
    {
        $response = $this->handle(self::BASE_URI . '/shelves/1/relationships/' . $relationship, 'PATCH', ['data' => $data]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * What the reader saw at the last run of `$hook`.
     *
     * @return array<string, mixed>
     */
    protected function seenAt(string $hook): array
    {
        $seen = null;
        foreach (OrderWriteWatcher::$seen as [$name, $read]) {
            if ($name === $hook) {
                $seen = $read;
            }
        }
        self::assertIsArray($seen, \sprintf('No %s hook ran.', $hook));

        return $seen;
    }

    /**
     * @param array<mixed> $rows
     *
     * @return array<string, int|null>
     */
    protected static function itemPositions(array $rows): array
    {
        $positions = [];
        foreach ($rows as $row) {
            self::assertInstanceOf(OrderShelfItem::class, $row);
            $positions[$row->key()] = $row->position;
        }
        \asort($positions);

        return $positions;
    }

    /**
     * @param array<mixed> $books
     *
     * @return array<array-key, int|null>
     */
    protected static function bookPositions(array $books): array
    {
        $positions = [];
        foreach ($books as $book) {
            self::assertInstanceOf(OrderBook::class, $book);
            $positions[(string) $book->id] = $book->position;
        }
        \asort($positions);

        return $positions;
    }

    /**
     * The `type:id` of each member of a document's primary data, in order.
     *
     * @return list<string>
     */
    protected function members(string $path): array
    {
        $response = $this->handle(self::BASE_URI . $path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);

        return \array_values(\array_map(static fn(mixed $item): string => \is_array($item) && \is_string($item['type'] ?? null) && \is_string($item['id'] ?? null) ? $item['type'] . ':' . $item['id'] : '', $data));
    }

    /**
     * The ids of a document's primary data, in order.
     *
     * @return list<string>
     */
    protected function ids(string $path): array
    {
        return \array_map(static fn(string $member): string => \substr($member, (int) \strpos($member, ':') + 1), $this->members($path));
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    private function atomic(array $operations): Response
    {
        $kernel = static::$kernel;
        self::assertNotNull($kernel);

        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        $request = Request::create(self::BASE_URI . '/operations', 'POST', server: [
            'CONTENT_TYPE' => $ext,
            'HTTP_ACCEPT' => $ext,
        ], content: \json_encode(['atomic:operations' => $operations], \JSON_THROW_ON_ERROR));

        $response = $kernel->handle($request);
        $this->restoreHandlers();

        return $response;
    }
}
