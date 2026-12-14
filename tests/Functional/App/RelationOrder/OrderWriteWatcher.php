<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder;

use haddowg\JsonApiBundle\Event\BeforeRelationshipCommitEvent;
use haddowg\JsonApiBundle\Event\BeforeUpdateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Records what a test's reader sees of a shelf at the hooks that run after its
 * relationships are applied: `BeforeUpdate`, and `BeforeRelationshipCommit` for each
 * relationship written. It reads nothing until a test sets {@see $reader}.
 */
final class OrderWriteWatcher implements EventSubscriberInterface
{
    /**
     * @var (\Closure(OrderShelf): array<string, mixed>)|null
     */
    public static ?\Closure $reader = null;

    /**
     * What the reader returned at each hook, keyed `update` or `commit:<relationship>`, in
     * the order they ran.
     *
     * @var list<array{0: string, 1: array<string, mixed>}>
     */
    public static array $seen = [];

    /**
     * Whether the next `BeforeUpdate` refuses the write.
     */
    public static bool $refuse = false;

    public static function reset(): void
    {
        self::$reader = null;
        self::$seen = [];
        self::$refuse = false;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            BeforeUpdateEvent::class => 'onBeforeUpdate',
            BeforeRelationshipCommitEvent::class => 'onBeforeRelationshipCommit',
        ];
    }

    public function onBeforeUpdate(BeforeUpdateEvent $event): void
    {
        $this->record('update', $event->entity);
        if (self::$refuse) {
            self::$refuse = false;

            throw new AccessDeniedHttpException('Refused by the test.');
        }
    }

    public function onBeforeRelationshipCommit(BeforeRelationshipCommitEvent $event): void
    {
        $this->record('commit:' . $event->relation->name(), $event->parent);
    }

    private function record(string $hook, object $shelf): void
    {
        if (self::$reader !== null && $shelf instanceof OrderShelf) {
            self::$seen[] = [$hook, (self::$reader)($shelf)];
        }
    }
}
