<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Sort\SortByField;

final class CtSetResource extends AbstractResource
{
    public static string $type = 'ct-sets';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsToMany::make('tracks', 'ct-tracks')
                ->fields(Str::make('clock'))
                ->withSorts(...\array_map(static fn(string $column): SortByField => SortByField::make('cue_' . $column, 'pivot.' . $column), HoldsTimes::COLUMNS))
                ->paginate(CursorPaginator::make()),
        ];
    }
}
