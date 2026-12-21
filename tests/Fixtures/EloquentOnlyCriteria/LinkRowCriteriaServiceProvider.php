<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\EloquentOnlyCriteria;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\LinkRows\Board;
use Workbench\App\LinkRows\Fixtures;
use Workbench\App\LinkRows\Note;
use Workbench\App\LinkRows\NoteResource;
use Workbench\App\LinkRows\Photo;
use Workbench\App\LinkRows\PhotoResource;
use Workbench\App\Models\Board as BoardModel;
use Workbench\App\Models\BoardItem;
use Workbench\App\Models\Note as NoteModel;
use Workbench\App\Models\Photo as PhotoModel;

/**
 * {@see PlacedBoardResource} and its notes and photos over the store named by
 * `link_row_criteria.store`, `eloquent` or `memory`.
 *
 * @internal
 */
final class LinkRowCriteriaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([PlacedBoardResource::class, NoteResource::class, PhotoResource::class]);

        if (config('link_row_criteria.store') !== 'memory') {
            JsonApi::provider(new EloquentDataProvider(['boards' => BoardModel::class, 'notes' => NoteModel::class, 'photos' => PhotoModel::class]), priority: -128);

            return;
        }

        $notes = [];
        foreach (Fixtures::notes() as $id => $title) {
            $notes[(string) $id] = new Note((string) $id, $title);
        }
        $photos = [];
        foreach (Fixtures::photos() as $id => $caption) {
            $photos[(string) $id] = new Photo((string) $id, $caption);
        }
        $boards = [];
        foreach (Fixtures::boards() as $id => $row) {
            $items = \array_map(static fn(array $item): BoardItem => new BoardItem(['item_type' => $item['type'], 'item_id' => $item['id'], 'position' => $item['position'], 'label' => $item['label']]), $row['items']);
            $boards[(string) $id] = new Board((string) $id, $row['name'], $items);
        }

        $identify = static fn(object $row): string => \property_exists($row, 'id') && \is_string($row->id) ? $row->id : '';
        JsonApi::provider(new InMemoryDataProvider('boards', $boards, identify: $identify));
        JsonApi::provider(new InMemoryDataProvider('notes', $notes, identify: $identify));
        JsonApi::provider(new InMemoryDataProvider('photos', $photos, identify: $identify));
    }
}
