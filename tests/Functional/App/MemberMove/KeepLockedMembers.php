<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiBundle\Event\BeforeMemberMoveEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Refuses moving member "Ann" and item "One", as an application's own listener would.
 */
#[AsEventListener]
final class KeepLockedMembers
{
    public function __invoke(BeforeMemberMoveEvent $event): void
    {
        if (Accessor::get($event->member, 'name') === 'Ann' || Accessor::get($event->member, 'title') === 'One') {
            throw new MemberLocked();
        }
    }
}
