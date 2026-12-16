<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Security;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApiBundle\Event\BeforeActionEvent;
use haddowg\JsonApiBundle\Event\BeforeDeleteEvent;
use haddowg\JsonApiBundle\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiBundle\EventListener\ResourceHookSubscriber;
use haddowg\JsonApiBundle\Security\ResourceSecurityRegistry;
use haddowg\JsonApiBundle\Security\ResourceSecuritySubscriber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Without an authorization checker the subscriber refuses an operation gated by an
 * expression instead of letting it through. The build normally
 * stops this case first; this is the runtime fallback. Every gate listens above the
 * priority the resource hook methods run at.
 */
final class ResourceSecuritySubscriberTest extends TestCase
{
    #[Test]
    public function everyGateListensAboveTheHooks(): void
    {
        self::assertGreaterThan(0, ResourceSecuritySubscriber::PRIORITY);

        $hooks = ResourceHookSubscriber::getSubscribedEvents();
        foreach (ResourceSecuritySubscriber::getSubscribedEvents() as $event => [, $priority]) {
            self::assertSame(ResourceSecuritySubscriber::PRIORITY, $priority, $event);
        }
        foreach ($hooks as $event => $listener) {
            self::assertIsString($listener, $event);
        }
    }

    #[Test]
    public function aResourceExpressionWithoutACheckerIsRefused(): void
    {
        $subscriber = new ResourceSecuritySubscriber(null, new ResourceSecurityRegistry([
            'widgets' => ['delete' => "is_granted('ROLE_ADMIN')"],
        ]));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be evaluated');

        $subscriber->onBeforeDelete($this->deleteEvent());
    }

    #[Test]
    public function anActionExpressionWithoutACheckerIsRefused(): void
    {
        $subscriber = new ResourceSecuritySubscriber(null, new ResourceSecurityRegistry());

        $this->expectException(\LogicException::class);

        $subscriber->onBeforeAction(new BeforeActionEvent('widgets', 'archive', null, "is_granted('ROLE_ADMIN')"));
    }

    #[Test]
    public function documentationOnlyDeclarationsNeedNoChecker(): void
    {
        $subscriber = new ResourceSecuritySubscriber(null, new ResourceSecurityRegistry([
            'widgets' => ['default' => true, 'delete' => false],
        ]));

        $subscriber->onBeforeDelete($this->deleteEvent());
        $subscriber->onBeforeAction(new BeforeActionEvent('widgets', 'archive', null, null));

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aMemberLeavingAParentOfTheWrittenTypeAnswersToTheRelationsMutateExpression(): void
    {
        $checker = $this->checker(['mutate']);
        $from = new \stdClass();

        $this->subscriber($checker)->onBeforeMemberMove($this->moveEvent($from, 'widgets'));

        self::assertSame([['mutate', $from]], $checker->asked);
    }

    #[Test]
    public function aMemberLeavingAParentOfAnotherTypeAnswersToThatTypesUpdateExpression(): void
    {
        $checker = $this->checker(['update-gadgets']);
        $from = new \stdClass();

        $this->subscriber($checker)->onBeforeMemberMove($this->moveEvent($from, 'gadgets'));

        self::assertSame([['update-gadgets', $from]], $checker->asked);
    }

    #[Test]
    public function aRefusedParentFallsBackToTheMembersOwnUpdateExpression(): void
    {
        $checker = $this->checker(['update-parts']);
        $from = new \stdClass();
        $event = $this->moveEvent($from, 'gadgets');

        $this->subscriber($checker)->onBeforeMemberMove($event);

        self::assertSame([['update-gadgets', $from], ['update-parts', $event->member]], $checker->asked);
    }

    /**
     * @param list<string> $granted the expressions the checker grants
     */
    private function checker(array $granted): RecordingAuthorizationChecker
    {
        return new RecordingAuthorizationChecker($granted);
    }

    private function subscriber(AuthorizationCheckerInterface $checker): ResourceSecuritySubscriber
    {
        return new ResourceSecuritySubscriber($checker, new ResourceSecurityRegistry([
            'widgets' => ['update' => 'update-widgets'],
            'gadgets' => ['update' => 'update-gadgets'],
            'parts' => ['update' => 'update-parts'],
        ]));
    }

    private function moveEvent(object $from, string $fromType): BeforeMemberMoveEvent
    {
        return new BeforeMemberMoveEvent(
            'widgets',
            $this->createStub(JsonApiRequestInterface::class),
            new \stdClass(),
            HasMany::make('parts', 'parts')->security(mutate: 'mutate')->build(),
            new \stdClass(),
            $from,
            'default',
            $fromType,
        );
    }

    private function deleteEvent(): BeforeDeleteEvent
    {
        return new BeforeDeleteEvent('widgets', $this->createStub(JsonApiRequestInterface::class), new \stdClass(), 'default');
    }
}
