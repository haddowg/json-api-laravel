<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Filter\WhereThroughIn;
use haddowg\JsonApi\Resource\Sort\SortByField;

/**
 * Albums, whose default-named id is stored in their `identifier` alternate key.
 */
final class AkAlbumResource extends AbstractResource
{
    public static string $type = 'ak-albums';

    public function fields(): array
    {
        return [
            Id::make()->storedAs('identifier')->uuid()->allowClientId()->generated()->sortable(),
            Str::make('title'),
            BelongsTo::make('artist', 'ak-artists')->nullable(),
            BelongsTo::make('label', 'ak-labels')->nullable(),
            BelongsToMany::make('features', 'ak-artists')->withData(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereIdIn::make(),
            WhereIdIn::make('artist'),
            WhereIdIn::make('features'),
            Where::make('artistName', 'name')->through('artist'),
            WhereThrough::make('artistIs', 'artist'),
            WhereThroughIn::make('artistIn', 'artist'),
        ];
    }

    public function sorts(): array
    {
        return [
            SortByField::make('title'),
            SortByField::make('artistName', 'name')->through('artist'),
            SortByField::make('artistId', 'id')->through('artist'),
        ];
    }

    public function getType(mixed $object): string
    {
        return $object instanceof AkAlbum || $object instanceof AkAlbumRecord ? static::$type : '';
    }
}
