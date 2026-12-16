<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\MemberMoveRule\MrBook;
use Workbench\App\MemberMoveRule\MrBookResource;
use Workbench\App\MemberMoveRule\MrShelf;
use Workbench\App\MemberMoveRule\MrShelfResource;

/**
 * The member-move rule suite on the in-memory witness. Shelves 1 "Red" and 2 "Blue". Books 1
 * and 2 are on shelf 1, book 3 on none and book 4 on shelf 2, and shelf 1 lends and features
 * book 1.
 */
final class MemberMoveRuleInMemoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([MrShelfResource::class, MrBookResource::class]);

        /** @var InMemorySnapshotCoordinator $coordinator */
        $coordinator = $this->app->make(InMemorySnapshotCoordinator::class);
        $identify = static function (object $item): string {
            $id = Accessor::get($item, 'id');

            return \is_scalar($id) ? (string) $id : '';
        };
        $assignId = static function (object $item, string $id): void {
            Accessor::set($item, 'id', $id);
        };

        $red = new MrShelf('1', 'Red');
        $blue = new MrShelf('2', 'Blue');
        $shelves = new InMemoryDataProvider('mr-shelves', ['1' => $red, '2' => $blue], identify: $identify, assignId: $assignId, coordinator: $coordinator);
        $books = new InMemoryDataProvider('mr-books', [
            '1' => new MrBook('1', 'One', $red, $red, $red),
            '2' => new MrBook('2', 'Two', $red),
            '3' => new MrBook('3', 'Three'),
            '4' => new MrBook('4', 'Four', $blue),
        ], identify: $identify, assignId: $assignId, coordinator: $coordinator);
        JsonApi::provider($shelves);
        JsonApi::provider($books);

        $resolver = static fn(string $type, string $id): ?object => match ($type) {
            'mr-shelves' => $shelves->store()->find($id),
            'mr-books' => $books->store()->find($id),
            default => null,
        };
        JsonApi::persister(new InMemoryDataPersister('mr-shelves', $shelves->store(), static fn(): MrShelf => new MrShelf(), $resolver));
        JsonApi::persister(new InMemoryDataPersister('mr-books', $books->store(), static fn(): MrBook => new MrBook(), $resolver));
    }
}
