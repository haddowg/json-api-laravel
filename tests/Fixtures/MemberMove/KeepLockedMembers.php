<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MemberMove;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\Event\BeforeMemberMoveEvent;

/**
 * Refuses moving member "Ann" and item "One", as an application's own listener would.
 *
 * @internal
 */
final class KeepLockedMembers
{
    public function handle(BeforeMemberMoveEvent $event): void
    {
        if (Accessor::get($event->member, 'name') === 'Ann' || Accessor::get($event->member, 'title') === 'One') {
            throw new MemberLocked();
        }
    }
}
