<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiBundle\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiBundle\Event\BeforeRelationshipMutateEvent;
use haddowg\JsonApiBundle\Event\BeforeSaveEvent;
use haddowg\JsonApiBundle\Tests\Functional\App\GateOrder\Doctrine\GateDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\GateOrder\GateFactory;
use haddowg\JsonApiBundle\Tests\Functional\App\GateOrder\GateLog;
use haddowg\JsonApiBundle\Tests\Functional\App\MemberMove\MemberLocked;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * `BeforeMemberMoveEvent` on a relation the Doctrine persister reports moves for: it fires
 * for each member an add or replace gives a new parent, on every write path, before a
 * before hook, and a listener that throws refuses the write. Runs over the gate-order
 * widgets: widget 4 "child" is a child of widget 2, and widget 3 has no parent.
 */
final class DoctrineMemberMoveHookTest extends JsonApiFunctionalTestCase
{
    /**
     * Each event the suite listens to, in the order it fired.
     *
     * @var list<object>
     */
    private array $events = [];

    private bool $refuseTheChild = false;

    protected static function getKernelClass(): string
    {
        return GateDoctrineTestKernel::class;
    }

    protected function tearDown(): void
    {
        GateLog::reset();
        parent::tearDown();
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        // One flush per widget, so each takes the id the seed gives it.
        $widgets = GateFactory::seed();
        $relations = [];
        foreach ($widgets as $id => $widget) {
            $relations[$id] = [$widget->partner, $widget->parent, $widget->children->toArray()];
            $widget->partner = $widget->parent = null;
            $widget->children->clear();
            $entityManager->persist($widget);
            $entityManager->flush();
        }
        foreach ($widgets as $id => $widget) {
            [$widget->partner, $widget->parent] = $relations[$id];
            foreach ($relations[$id][2] as $child) {
                $widget->children->add($child);
            }
        }
        $entityManager->flush();
        $entityManager->clear();

        $this->events = [];
        $this->refuseTheChild = false;
        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $record = function (object $event): void {
            $this->events[] = $event;
        };
        $dispatcher->addListener(BeforeSaveEvent::class, $record);
        $dispatcher->addListener(BeforeRelationshipMutateEvent::class, $record);
        $dispatcher->addListener(BeforeMemberMoveEvent::class, function (BeforeMemberMoveEvent $event): void {
            $this->events[] = $event;
            if ($this->refuseTheChild && Accessor::get($event->member, 'name') === 'child') {
                throw new MemberLocked();
            }
        });
    }

    #[Test]
    public function anAddCarriesTheMemberAndTheParentItLeaves(): void
    {
        $response = $this->as('admin', '/gateWidgets/1/relationships/children', 'POST', ['data' => [$this->widget('4')]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('gateWidgets', $moves[0]->type);
        self::assertSame('default', $moves[0]->serverName);
        self::assertSame('children', $moves[0]->relation->name());
        self::assertSame('1', $this->idOf($moves[0]->parent));
        self::assertSame('4', $this->idOf($moves[0]->member));
        self::assertNotNull($moves[0]->from);
        self::assertSame('2', $this->idOf($moves[0]->from));
        self::assertSame('gateWidgets', $moves[0]->fromType);
        self::assertSame('POST', $moves[0]->request->getMethod());
        // The move is gated ahead of the before hook.
        self::assertInstanceOf(BeforeMemberMoveEvent::class, $this->events[0]);
        self::assertInstanceOf(BeforeRelationshipMutateEvent::class, $this->events[1]);
    }

    #[Test]
    public function aMemberNoParentHoldsLeavesNone(): void
    {
        $response = $this->as('admin', '/gateWidgets/1/relationships/children', 'POST', ['data' => [$this->widget('3')]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('3', $this->idOf($moves[0]->member));
        self::assertNull($moves[0]->from);
        self::assertNull($moves[0]->fromType);
    }

    #[Test]
    public function aCreateCarriesTheNewParentAndTheParentTheMemberLeaves(): void
    {
        $response = $this->as('admin', '/gateWidgets', 'POST', ['data' => [
            'type' => 'gateWidgets',
            'attributes' => ['name' => 'fresh', 'owner' => 'user'],
            'relationships' => ['children' => ['data' => [$this->widget('4')]]],
        ]]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('4', $this->idOf($moves[0]->member));
        self::assertNotNull($moves[0]->from);
        self::assertSame('2', $this->idOf($moves[0]->from));
        self::assertInstanceOf(BeforeMemberMoveEvent::class, $this->events[0]);
        self::assertSame([], $this->childrenOf('2'));
    }

    #[Test]
    public function aMemberTheParentHoldsAndARemoveMoveNothing(): void
    {
        self::assertSame(200, $this->as('admin', '/gateWidgets/2/relationships/children', 'POST', ['data' => [$this->widget('4')]])->getStatusCode());
        self::assertSame(200, $this->as('admin', '/gateWidgets/2/relationships/children', 'PATCH', ['data' => [$this->widget('4')]])->getStatusCode());
        self::assertSame(200, $this->as('admin', '/gateWidgets/1/relationships/children', 'DELETE', ['data' => [$this->widget('4')]])->getStatusCode());

        self::assertSame([], $this->moves());
    }

    #[Test]
    public function aListenerRefusesAnAdd(): void
    {
        $this->refuseTheChild = true;

        $this->assertLocked($this->as('admin', '/gateWidgets/1/relationships/children', 'POST', ['data' => [$this->widget('4')]]));
        self::assertSame([], $this->hooks());
    }

    #[Test]
    public function aListenerRefusesAReplace(): void
    {
        $this->refuseTheChild = true;

        $this->assertLocked($this->as('admin', '/gateWidgets/1/relationships/children', 'PATCH', ['data' => [$this->widget('3'), $this->widget('4')]]));
        self::assertSame([], $this->hooks());
        // Widget 3 was allowed and comes first, and is not moved either.
        self::assertSame([], $this->childrenOf('1'));
    }

    #[Test]
    public function aListenerRefusesAnUpdateNamingTheMember(): void
    {
        $this->refuseTheChild = true;

        $response = $this->as('admin', '/gateWidgets/1', 'PATCH', ['data' => [
            'type' => 'gateWidgets',
            'id' => '1',
            'attributes' => ['name' => 'renamed'],
            'relationships' => ['children' => ['data' => [$this->widget('4')]]],
        ]]);

        $this->assertLocked($response);
        self::assertSame([], $this->hooks());
        self::assertSame('mine', $this->nameOf('1'));
    }

    #[Test]
    public function aListenerRefusesACreateNamingTheMember(): void
    {
        $this->refuseTheChild = true;

        $response = $this->as('admin', '/gateWidgets', 'POST', ['data' => [
            'type' => 'gateWidgets',
            'attributes' => ['name' => 'fresh', 'owner' => 'user'],
            'relationships' => ['children' => ['data' => [$this->widget('4')]]],
        ]]);

        $this->assertLocked($response);
        // Nothing was stored and no hook ran.
        self::assertSame([], $this->hooks());
        $widgets = $this->decode($this->as('admin', '/gateWidgets'))['data'] ?? null;
        self::assertIsArray($widgets);
        self::assertCount(4, $widgets);
    }

    #[Test]
    public function aListenerRefusesInsideAnAtomicBatch(): void
    {
        $this->refuseTheChild = true;

        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'gateWidgets', 'id' => '1'], 'data' => ['type' => 'gateWidgets', 'id' => '1', 'attributes' => ['name' => 'renamed']]],
            ['op' => 'add', 'ref' => ['type' => 'gateWidgets', 'id' => '1', 'relationship' => 'children'], 'data' => [$this->widget('4')]],
        ]);

        $this->assertLocked($response);
        // The batch rolled back its first operation.
        self::assertSame('mine', $this->nameOf('1'));
    }

    #[Test]
    public function aMoveTheSecurityGateRefusesNeverReachesAListener(): void
    {
        // `user` may update widget 1, but neither widget 2, which holds the child, nor the child.
        $response = $this->as('user', '/gateWidgets/1/relationships/children', 'POST', ['data' => [$this->widget('4')]]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([], $this->moves());
    }

    private function assertLocked(Response $response): void
    {
        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);
        self::assertIsArray($errors[0] ?? null);
        self::assertSame('MEMBER_LOCKED', $errors[0]['code'] ?? null);
        self::assertSame([['type' => 'gateWidgets', 'id' => '4']], $this->childrenOf('2'));
    }

    /**
     * @return list<BeforeMemberMoveEvent>
     */
    private function moves(): array
    {
        return \array_values(\array_filter($this->events, static fn(object $event): bool => $event instanceof BeforeMemberMoveEvent));
    }

    /**
     * The before hooks that ran.
     *
     * @return list<object>
     */
    private function hooks(): array
    {
        return \array_values(\array_filter($this->events, static fn(object $event): bool => !$event instanceof BeforeMemberMoveEvent));
    }

    private function childrenOf(string $id): mixed
    {
        return $this->decode($this->as('admin', '/gateWidgets/' . $id . '/relationships/children'))['data'] ?? null;
    }

    private function nameOf(string $id): mixed
    {
        $data = $this->decode($this->as('admin', '/gateWidgets/' . $id))['data'] ?? null;
        self::assertIsArray($data);
        self::assertIsArray($data['attributes'] ?? null);

        return $data['attributes']['name'] ?? null;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function as(string $user, string $path, string $method = 'GET', ?array $body = null): Response
    {
        return $this->handle($path, $method, $body, ['HTTP_AUTHORIZATION' => 'Bearer ' . $user]);
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    private function atomic(array $operations): Response
    {
        $kernel = static::$kernel;
        self::assertNotNull($kernel);

        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        $request = Request::create('/operations', 'POST', server: [
            'CONTENT_TYPE' => $ext,
            'HTTP_ACCEPT' => $ext,
            'HTTP_AUTHORIZATION' => 'Bearer admin',
        ], content: \json_encode(['atomic:operations' => $operations], \JSON_THROW_ON_ERROR));
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
        $this->restoreHandlers();

        return $response;
    }

    /**
     * @return array{type: string, id: string}
     */
    private function widget(string $id): array
    {
        return ['type' => 'gateWidgets', 'id' => $id];
    }

    private function idOf(object $widget): string
    {
        $id = Accessor::get($widget, 'id');

        return \is_scalar($id) ? (string) $id : '';
    }
}
