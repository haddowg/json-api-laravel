<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApiLaravel\Eloquent\BinaryUuidEncoder;

final class CcMasterResource extends AbstractResource
{
    public static string $type = 'cc-masters';

    public function fields(): array
    {
        return [Id::make()->uuid()->encodeUsing(new BinaryUuidEncoder())];
    }

    public function sorts(): array
    {
        return [SortByField::make('rank')];
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return CursorPaginator::make();
    }
}
