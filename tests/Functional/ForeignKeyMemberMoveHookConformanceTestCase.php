<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiBundle\Event\BeforeEmbeddedRelationshipWriteEvent;
use haddowg\JsonApiBundle\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiBundle\Event\BeforeRelationshipMutateEvent;
use haddowg\JsonApiBundle\Event\BeforeSaveEvent;
use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * `BeforeMemberMoveEvent` on a relation written through a foreign key: `fk-teams` takes
 * `fk-members` through their `team`, and the creatable `fk-squads` takes `fk-items` through
 * their `owner` field. Team 1 holds members 1 to 3 and team 2 member 4. The kernel's
 * {@see \haddowg\JsonApiBundle\Tests\Functional\App\MemberMove\KeepLockedMembers} listener
 * refuses moving member 1, "Ann", and item 1, "One". Runs on the Doctrine and in-memory kernels, as
 * the Laravel adapter's suite does.
 */
abstract class ForeignKeyMemberMoveHookConformanceTestCase extends JsonApiFunctionalTestCase
{
    /**
     * Each event the suite listens to, in the order it fired.
     *
     * @var list<object>
     */
    private array $events = [];

    /**
     * Each relation whose own mutate gate ran, with how many events had fired by then.
     *
     * @var list<array{0: string, 1: int}>
     */
    private array $gates = [];

    protected function afterBoot(): void
    {
        $this->events = [];
        $this->gates = [];
        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        $record = function (object $event): void {
            $this->events[] = $event;
        };
        $dispatcher->addListener(BeforeSaveEvent::class, $record);
        $dispatcher->addListener(BeforeRelationshipMutateEvent::class, $record);
        // Ahead of the kernel's refusing listener, so a refused move is recorded too.
        $dispatcher->addListener(BeforeMemberMoveEvent::class, $record, 1);
        $dispatcher->addListener(BeforeEmbeddedRelationshipWriteEvent::class, function (BeforeEmbeddedRelationshipWriteEvent $event): void {
            $this->gates[] = [$event->relation->name(), \count($this->events)];
        });
    }

    #[Test]
    public function anAddCarriesTheMemberAndTheParentItLeaves(): void
    {
        $response = $this->handle('/fk-teams/2/relationships/members', 'POST', ['data' => [$this->member('2')]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('fk-teams', $moves[0]->type);
        self::assertSame('default', $moves[0]->serverName);
        self::assertSame('members', $moves[0]->relation->name());
        self::assertSame('2', $this->idOf($moves[0]->parent));
        self::assertSame('2', $this->idOf($moves[0]->member));
        self::assertNotNull($moves[0]->from);
        self::assertSame('1', $this->idOf($moves[0]->from));
        self::assertSame('fk-teams', $moves[0]->fromType);
        // The move is gated ahead of the before hook.
        self::assertInstanceOf(BeforeMemberMoveEvent::class, $this->events[0]);
        self::assertInstanceOf(BeforeRelationshipMutateEvent::class, $this->events[1]);
    }

    #[Test]
    public function aListenerRefusesAnAdd(): void
    {
        $this->assertLocked($this->handle('/fk-teams/2/relationships/members', 'POST', ['data' => [$this->member('1')]]));
        self::assertSame([], $this->hooks());
    }

    #[Test]
    public function aListenerRefusesAReplace(): void
    {
        $this->assertLocked($this->handle('/fk-teams/2/relationships/members', 'PATCH', ['data' => [$this->member('4'), $this->member('2'), $this->member('1')]]));
        self::assertSame([], $this->hooks());
    }

    #[Test]
    public function aListenerRefusesAnUpdateNamingTheMember(): void
    {
        $response = $this->handle('/fk-teams/2', 'PATCH', ['data' => [
            'type' => 'fk-teams',
            'id' => '2',
            'attributes' => ['name' => 'Renamed'],
            'relationships' => ['members' => ['data' => [$this->member('4'), $this->member('1')]]],
        ]]);

        $this->assertLocked($response);
        self::assertSame([], $this->hooks());
        self::assertSame('Blue', $this->attributeOf('/fk-teams/2', 'name'));
    }

    #[Test]
    public function aListenerRefusesACreateNamingTheMember(): void
    {
        $response = $this->handle('/fk-squads', 'POST', ['data' => [
            'type' => 'fk-squads',
            'attributes' => ['name' => 'Green'],
            'relationships' => ['items' => ['data' => [['type' => 'fk-items', 'id' => '2'], ['type' => 'fk-items', 'id' => '1']]]],
        ]]);

        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        // Nothing was stored and no hook ran.
        self::assertSame([], $this->hooks());
        self::assertSame('ada', $this->attributeOf('/fk-items/2', 'owner'));
    }

    #[Test]
    public function aCreateMovesAMemberTheListenerAllows(): void
    {
        $response = $this->handle('/fk-squads', 'POST', ['data' => [
            'type' => 'fk-squads',
            'attributes' => ['name' => 'Green'],
            'relationships' => ['items' => ['data' => [['type' => 'fk-items', 'id' => '2']]]],
        ]]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('fk-squads', $moves[0]->type);
        self::assertSame('2', $this->idOf($moves[0]->member));
        self::assertNull($moves[0]->fromType);
        self::assertInstanceOf(BeforeMemberMoveEvent::class, $this->events[0]);
        // The relation's own mutate gate ran before the move, the hooks and the insert.
        self::assertSame([['items', 0]], $this->gates);
        $created = $this->decode($response)['data'] ?? null;
        self::assertIsArray($created);
        self::assertSame($created['id'] ?? null, $this->attributeOf('/fk-items/2', 'owner'));
    }

    #[Test]
    public function aListenerRefusesInsideAnAtomicBatch(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'fk-teams', 'id' => '2'], 'data' => ['type' => 'fk-teams', 'id' => '2', 'attributes' => ['name' => 'Renamed']]],
            ['op' => 'add', 'ref' => ['type' => 'fk-teams', 'id' => '2', 'relationship' => 'members'], 'data' => [$this->member('1')]],
        ]);

        $this->assertLocked($response);
        // The batch rolled back its first operation.
        self::assertSame('Blue', $this->attributeOf('/fk-teams/2', 'name'));
    }

    #[Test]
    public function theDocumentOffersTheListenersErrorOnTheOperationsItsScopeNames(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        /** @var array<string, mixed> $document */
        $document = \json_decode($factory->forServer('default')->toJsonString(), true, 512, \JSON_THROW_ON_ERROR);

        $offering = [];
        foreach ((array) ($document['paths'] ?? []) as $path => $operations) {
            foreach ((array) $operations as $method => $operation) {
                if (\str_contains((string) \json_encode($operation), 'MEMBER_LOCKED')) {
                    $offering[] = \strtoupper((string) $method) . ' ' . $path;
                }
            }
        }
        \sort($offering);

        self::assertSame([
            'PATCH /fk-teams/{id}',
            'PATCH /fk-teams/{id}/relationships/members',
            'POST /fk-teams/{id}/relationships/members',
            'POST /operations',
        ], $offering);
    }

    protected function assertLocked(Response $response): void
    {
        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);
        self::assertIsArray($errors[0] ?? null);
        self::assertSame('MEMBER_LOCKED', $errors[0]['code'] ?? null);
        self::assertSame(['1', '2', '3'], $this->membersOf('1'));
        self::assertSame(['4'], $this->membersOf('2'));
    }

    /**
     * @return list<BeforeMemberMoveEvent>
     */
    protected function moves(): array
    {
        return \array_values(\array_filter($this->events, static fn(object $event): bool => $event instanceof BeforeMemberMoveEvent));
    }

    /**
     * The before hooks that ran.
     *
     * @return list<object>
     */
    protected function hooks(): array
    {
        return \array_values(\array_filter($this->events, static fn(object $event): bool => !$event instanceof BeforeMemberMoveEvent));
    }

    /**
     * @return list<string>
     */
    private function membersOf(string $team): array
    {
        $members = $this->decode($this->handle('/fk-teams/' . $team . '/relationships/members?page[size]=10'))['data'] ?? null;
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

    private function attributeOf(string $path, string $name): mixed
    {
        $data = $this->decode($this->handle($path))['data'] ?? null;
        self::assertIsArray($data);
        self::assertIsArray($data['attributes'] ?? null);

        return $data['attributes'][$name] ?? null;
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

    /**
     * @return array{type: string, id: string}
     */
    protected function member(string $id): array
    {
        return ['type' => 'fk-members', 'id' => $id];
    }

    protected function idOf(object $row): string
    {
        $id = Accessor::get($row, 'id');

        return \is_scalar($id) ? (string) $id : '';
    }
}
