<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;

final class TrackResource extends AbstractResource
{
    public static string $type = 'tracks';

    public function fields(): array
    {
        return InverseCatalog::$fields[self::$type] ?? [
            Id::make(),
            Str::make('title')->sortable(),
            BelongsTo::make('album', 'albums')->nullable(),
            InverseCatalog::playlists(),
        ];
    }

    public function filters(): array
    {
        return isset(InverseCatalog::$fields[self::$type]) ? InverseCatalog::$filters[self::$type] ?? [] : [
            WhereHas::make('inPlaylist', 'playlists'),
            WhereDoesntHave::make('unlisted', 'playlists'),
            Where::make('playlistName', 'name')->through('playlists'),
            Where::make('curatorName', 'name')->through('playlists.curator'),
            WhereHas::make('curated', 'curator')->through('playlists'),
            WhereIdIn::make('playlists')->acceptsList(),
        ];
    }

    public function sorts(): array
    {
        return InverseCatalog::$sorts[self::$type] ?? [];
    }
}
