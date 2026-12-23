<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereHas;

final class EpisodeResource extends AbstractResource
{
    public static string $type = 'episodes';

    public function fields(): array
    {
        return InverseCatalog::$fields[self::$type] ?? [
            Id::make()->uuid(),
            Str::make('title')->sortable(),
            InverseCatalog::playlists(),
        ];
    }

    public function filters(): array
    {
        return isset(InverseCatalog::$fields[self::$type]) ? [] : [WhereHas::make('inPlaylist', 'playlists')];
    }
}
