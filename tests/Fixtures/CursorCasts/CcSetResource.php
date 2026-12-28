<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Sort\SortByField;

final class CcSetResource extends AbstractResource
{
    public static string $type = 'cc-sets';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsToMany::make('tracks', 'cc-tracks')
                ->fields(Str::make('number'))
                ->withSorts(...\array_map(static fn(string $column): SortByField => SortByField::make('cue_' . $column, 'pivot.' . $column), HoldsCasts::COLUMNS))
                ->paginate(CursorPaginator::make()),
        ];
    }
}
