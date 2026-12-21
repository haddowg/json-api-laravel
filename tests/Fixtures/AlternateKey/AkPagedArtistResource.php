<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Sort\SortByField;

/**
 * The artists again, paged by cursor, so a page's tiebreak is the row's key.
 */
final class AkPagedArtistResource extends AbstractResource
{
    public static string $type = 'ak-paged-artists';

    public function fields(): array
    {
        return [
            Id::make('identifier')->sortable(),
            Str::make('name'),
        ];
    }

    public function sorts(): array
    {
        return [SortByField::make('name')];
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return CursorPaginator::make()->withDefaultSize(1);
    }

    public function getType(mixed $object): string
    {
        return $object instanceof AkArtist || $object instanceof AkArtistRecord ? static::$type : '';
    }
}
