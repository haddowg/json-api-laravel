<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MemberMove;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiLaravel\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Workbench\App\ForeignKey\Domain\FkTeam;

/**
 * Adds `fk-squads`, the documented {@see MemberLocked} error and the
 * {@see KeepLockedMembers} listener to the in-memory foreign-key
 * suite.
 *
 * @internal
 */
final class MemberMoveInMemoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([SquadResource::class, MemberLocked::class]);

        /** @var InMemorySnapshotCoordinator $coordinator */
        $coordinator = $this->app->make(InMemorySnapshotCoordinator::class);
        $squads = new InMemoryDataProvider(
            'fk-squads',
            [],
            identify: static function (object $item): string {
                $id = Accessor::get($item, 'id');

                return \is_scalar($id) ? (string) $id : '';
            },
            assignId: static function (object $item, string $id): void {
                Accessor::set($item, 'id', $id);
            },
            coordinator: $coordinator,
        );
        JsonApi::provider($squads);
        JsonApi::persister(new InMemoryDataPersister('fk-squads', $squads->store(), static fn(): FkTeam => new FkTeam()));
    }

    public function boot(Dispatcher $events): void
    {
        $events->listen(BeforeMemberMoveEvent::class, KeepLockedMembers::class);
    }
}
