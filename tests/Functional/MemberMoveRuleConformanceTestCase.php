<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A write that would give a book a new shelf is refused with `MEMBER_MOVE_PROHIBITED` when
 * the book's own to-one to its shelf refuses replacement, on every write path, naming each
 * such book at its place in the linkage. Shelves 1 and 2 are seeded: books 1 and 2 are on
 * shelf 1, book 3 on none and book 4 on shelf 2, and shelf 1 lends and features book 1.
 * Runs on the Doctrine and in-memory kernels, as the Laravel adapter's suite does.
 */
abstract class MemberMoveRuleConformanceTestCase extends JsonApiFunctionalTestCase
{
    protected const string CODE = 'MEMBER_MOVE_PROHIBITED';

    /**
     * @var list<BeforeMemberMoveEvent>
     */
    private array $moves = [];

    protected function afterBoot(): void
    {
        $this->moves = [];
        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(BeforeMemberMoveEvent::class, function (BeforeMemberMoveEvent $event): void {
            $this->moves[] = $event;
        });
    }

    #[Test]
    public function anAddNamesEveryMemberThatMayNotMove(): void
    {
        // Book 1 sits on shelf 1 and book 3 on none; shelf 2 already holds book 4.
        $response = $this->handle('/mr-shelves/2/relationships/books', 'POST', ['data' => [$this->book('1'), $this->book('4'), $this->book('3')]]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        // The same bytes the other adapter answers.
        self::assertSame(
            '{"errors":[{"status":"403","code":"MEMBER_MOVE_PROHIBITED","title":"Moving a member is prohibited","detail":"Resource \'mr-books\' with id \'1\' cannot be moved into relationship \'books\'!","source":{"pointer":"\\/data\\/0"}},'
            . '{"status":"403","code":"MEMBER_MOVE_PROHIBITED","title":"Moving a member is prohibited","detail":"Resource \'mr-books\' with id \'3\' cannot be moved into relationship \'books\'!","source":{"pointer":"\\/data\\/2"}}],"jsonapi":{"version":"1.1"}}',
            $response->getContent(),
        );
        // The rule runs ahead of the move hook, and nothing moved.
        self::assertSame([], $this->moves);
        self::assertSame(['1', '2'], $this->members('1', 'books'));
        self::assertSame(['4'], $this->members('2', 'books'));
    }

    #[Test]
    public function aReplaceIsRefusedForTheMemberItWouldTake(): void
    {
        $response = $this->handle('/mr-shelves/2/relationships/books', 'PATCH', ['data' => [$this->book('4'), $this->book('2')]]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/data/1']], $this->errors($response));
        self::assertSame(['1', '2'], $this->members('1', 'books'));
    }

    #[Test]
    public function aMemberTheParentHoldsAndARemoveAreNotMoves(): void
    {
        self::assertSame(200, $this->handle('/mr-shelves/2/relationships/books', 'PATCH', ['data' => [$this->book('4')]])->getStatusCode());
        self::assertSame(200, $this->handle('/mr-shelves/2/relationships/books', 'POST', ['data' => [$this->book('4')]])->getStatusCode());
        // Removing a member of another shelf changes nothing and is not refused.
        self::assertSame(200, $this->handle('/mr-shelves/2/relationships/books', 'DELETE', ['data' => [$this->book('1')]])->getStatusCode());
        self::assertSame(['1', '2'], $this->members('1', 'books'));
    }

    #[Test]
    public function anUpdateNamingTheMemberIsRefused(): void
    {
        $response = $this->handle('/mr-shelves/2', 'PATCH', ['data' => [
            'type' => 'mr-shelves',
            'id' => '2',
            'attributes' => ['name' => 'Renamed'],
            'relationships' => ['books' => ['data' => [$this->book('4'), $this->book('1'), $this->book('2')]]],
        ]]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            [[self::CODE, '/data/relationships/books/data/1'], [self::CODE, '/data/relationships/books/data/2']],
            $this->errors($response),
        );
        self::assertSame('Blue', $this->nameOf('2'));
    }

    #[Test]
    public function aCreateNamingTheMemberIsRefused(): void
    {
        $response = $this->handle('/mr-shelves', 'POST', ['data' => [
            'type' => 'mr-shelves',
            'attributes' => ['name' => 'Green'],
            'relationships' => ['books' => ['data' => [$this->book('3')]]],
        ]]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/data/relationships/books/data/0']], $this->errors($response));
        $shelves = $this->decode($this->handle('/mr-shelves'))['data'] ?? null;
        self::assertIsArray($shelves);
        self::assertCount(2, $shelves);
    }

    #[Test]
    public function aPredicateIsAskedAboutTheRequest(): void
    {
        $locked = $this->handle('/mr-shelves/2/relationships/loans', 'POST', ['data' => [$this->book('1')]], ['HTTP_X_LOCKED' => '1']);
        self::assertSame(403, $locked->getStatusCode(), (string) $locked->getContent());
        self::assertSame([[self::CODE, '/data/0']], $this->errors($locked));
        self::assertSame(['1'], $this->members('1', 'loans'));

        $open = $this->handle('/mr-shelves/2/relationships/loans', 'POST', ['data' => [$this->book('1')]]);
        self::assertSame(200, $open->getStatusCode(), (string) $open->getContent());
        self::assertSame(['1'], $this->members('2', 'loans'));
        self::assertCount(1, $this->moves);
    }

    #[Test]
    public function aToOneWrittenThroughAForeignKeyIsRefusedAtItsLinkage(): void
    {
        $endpoint = $this->handle('/mr-shelves/2/relationships/featured', 'PATCH', ['data' => $this->book('1')]);
        self::assertSame(403, $endpoint->getStatusCode(), (string) $endpoint->getContent());
        self::assertSame([[self::CODE, '/data']], $this->errors($endpoint));

        $update = $this->handle('/mr-shelves/2', 'PATCH', ['data' => ['type' => 'mr-shelves', 'id' => '2', 'relationships' => ['featured' => ['data' => $this->book('3')]]]]);
        self::assertSame(403, $update->getStatusCode(), (string) $update->getContent());
        self::assertSame([[self::CODE, '/data/relationships/featured/data']], $this->errors($update));

        $featured = $this->decode($this->handle('/mr-shelves/1/relationships/featured'))['data'] ?? null;
        self::assertSame($this->book('1'), $featured);
    }

    #[Test]
    public function anAtomicBatchPointsAtTheOperation(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'mr-shelves', 'id' => '2'], 'data' => ['type' => 'mr-shelves', 'id' => '2', 'attributes' => ['name' => 'Renamed']]],
            ['op' => 'add', 'ref' => ['type' => 'mr-shelves', 'id' => '2', 'relationship' => 'books'], 'data' => [$this->book('4'), $this->book('1')]],
        ]);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/atomic:operations/1/data/1']], $this->errors($response));
        // The batch rolled back its first operation.
        self::assertSame('Blue', $this->nameOf('2'));

        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'mr-shelves', 'id' => '2'], 'data' => ['type' => 'mr-shelves', 'id' => '2', 'relationships' => ['books' => ['data' => [$this->book('1')]]]]],
        ]);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/atomic:operations/0/data/relationships/books/data/0']], $this->errors($response));
    }

    #[Test]
    public function aMemberCreatedEarlierInABatchHasNoParentAndMayNotBeAdded(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'mr-books', 'lid' => 'new', 'attributes' => ['title' => 'Five']]],
            ['op' => 'add', 'ref' => ['type' => 'mr-shelves', 'id' => '2', 'relationship' => 'books'], 'data' => [['type' => 'mr-books', 'lid' => 'new']]],
        ]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/atomic:operations/1/data/0']], $this->errors($response));
        $books = $this->decode($this->handle('/mr-books'))['data'] ?? null;
        self::assertIsArray($books);
        self::assertCount(4, $books);
    }

    #[Test]
    public function aMembersOwnCreateStillSetsItsParent(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'mr-books', 'attributes' => ['title' => 'Five'], 'relationships' => ['shelf' => ['data' => ['type' => 'mr-shelves', 'id' => '2']]]]],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['4', '5'], $this->members('2', 'books'));

        $direct = $this->handle('/mr-books', 'POST', ['data' => ['type' => 'mr-books', 'attributes' => ['title' => 'Six'], 'relationships' => ['shelf' => ['data' => ['type' => 'mr-shelves', 'id' => '2']]]]]);
        self::assertSame(201, $direct->getStatusCode(), (string) $direct->getContent());
        self::assertSame(['4', '5', '6'], $this->members('2', 'books'));
    }

    #[Test]
    public function theDocumentOffersTheCodeOnTheOperationsThatCanMoveAMember(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        /** @var array<string, mixed> $document */
        $document = \json_decode($factory->forServer('default')->toJsonString(), true, 512, \JSON_THROW_ON_ERROR);

        $offering = [];
        foreach ((array) ($document['paths'] ?? []) as $path => $operations) {
            foreach ((array) $operations as $method => $operation) {
                if (\str_contains((string) \json_encode($operation), self::CODE)) {
                    $offering[] = \strtoupper((string) $method) . ' ' . $path;
                }
            }
        }
        \sort($offering);

        $expected = [
            'PATCH /mr-shelves/{id}',
            'PATCH /mr-shelves/{id}/relationships/books',
            'PATCH /mr-shelves/{id}/relationships/featured',
            'PATCH /mr-shelves/{id}/relationships/loans',
            'POST /mr-shelves',
            'POST /mr-shelves/{id}/relationships/books',
            'POST /mr-shelves/{id}/relationships/loans',
            'POST /operations',
            ...$this->alsoOffering(),
        ];
        \sort($expected);

        self::assertSame($expected, $offering);
    }

    /**
     * The operations of relations only this kernel has.
     *
     * @return list<string>
     */
    protected function alsoOffering(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    protected function members(string $shelf, string $relation): array
    {
        $members = $this->decode($this->handle('/mr-shelves/' . $shelf . '/relationships/' . $relation))['data'] ?? null;
        self::assertIsArray($members);
        $ids = [];
        foreach ($members as $member) {
            self::assertIsArray($member);
            self::assertIsString($member['id'] ?? null);
            $ids[] = $member['id'];
        }
        \sort($ids);

        return $ids;
    }

    /**
     * @return list<array{0: mixed, 1: mixed}>
     */
    protected function errors(Response $response): array
    {
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);

        $out = [];
        foreach ($errors as $error) {
            self::assertIsArray($error);
            $source = $error['source'] ?? null;
            $out[] = [$error['code'] ?? null, \is_array($source) ? ($source['pointer'] ?? null) : null];
        }

        return $out;
    }

    /**
     * @return array{type: string, id: string}
     */
    protected function book(string $id): array
    {
        return ['type' => 'mr-books', 'id' => $id];
    }

    private function nameOf(string $shelf): mixed
    {
        $data = $this->decode($this->handle('/mr-shelves/' . $shelf))['data'] ?? null;
        self::assertIsArray($data);
        self::assertIsArray($data['attributes'] ?? null);

        return $data['attributes']['name'] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    private function atomic(array $operations): Response
    {
        $kernel = static::$kernel;
        self::assertNotNull($kernel);

        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        $request = Request::create('/operations', 'POST', server: ['CONTENT_TYPE' => $ext, 'HTTP_ACCEPT' => $ext], content: \json_encode(['atomic:operations' => $operations], \JSON_THROW_ON_ERROR));
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
        $this->restoreHandlers();

        return $response;
    }
}
