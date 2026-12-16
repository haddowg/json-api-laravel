<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\ReadOnlyRelationships\DraftRoNote;
use Workbench\App\ReadOnlyRelationships\RoNote;
use Workbench\App\ReadOnlyRelationships\RoNoteResource;

/**
 * The read-only relationship suite on the in-memory witness. Notes 1 "First", 2 "Second" and
 * 3 "Third"; note 3 is a child of note 1, and no note has a partner.
 */
final class ReadOnlyRelationshipsInMemoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([RoNoteResource::class, DraftRoNote::class]);

        $third = new RoNote('3', 'Third');
        $notes = new InMemoryDataProvider(
            'roNotes',
            [
                '1' => new RoNote('1', 'First', children: [$third]),
                '2' => new RoNote('2', 'Second'),
                '3' => $third,
            ],
            identify: static function (object $item): string {
                $id = Accessor::get($item, 'id');

                return \is_scalar($id) ? (string) $id : '';
            },
            assignId: static function (object $item, string $id): void {
                Accessor::set($item, 'id', $id);
            },
        );
        JsonApi::provider($notes);

        $resolver = static fn(string $type, string $id): ?object => $type === 'roNotes' ? $notes->store()->find($id) : null;
        JsonApi::persister(new InMemoryDataPersister('roNotes', $notes->store(), static fn(): RoNote => new RoNote(), $resolver));
    }
}
