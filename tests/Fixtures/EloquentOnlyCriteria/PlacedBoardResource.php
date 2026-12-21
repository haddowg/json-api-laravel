<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\EloquentOnlyCriteria;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use Workbench\App\Models\BoardItem;

/**
 * Boards whose link rows are ordered by {@see LinkRowPosition}, a sort that builds its own
 * Eloquent expression, numbered page by numbered page.
 */
#[AsJsonApiResource(readOnly: true)]
final class PlacedBoardResource extends AbstractResource
{
    public static string $type = 'boards';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            MorphToMany::make('items', ['notes', 'photos'])
                ->storedAs('boardItems')
                ->through(BoardItem::class)
                ->identifiedByRows(owner: 'board', type: 'item_type', id: 'item_id')
                ->fields(Integer::make('position'), Str::make('label')->nullable())
                ->defaultSort(new SortDirective(new LinkRowPosition(), descending: false))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2)),
        ];
    }
}
