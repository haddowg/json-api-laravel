<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Sort\SortByField;

final class CcTrackResource extends AbstractResource
{
    public static string $type = 'cc-tracks';

    public function fields(): array
    {
        return [Id::make()];
    }

    public function sorts(): array
    {
        return \array_map(static fn(string $column): SortByField => SortByField::make($column), [...HoldsCasts::COLUMNS, 'label']);
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return CursorPaginator::make();
    }
}
