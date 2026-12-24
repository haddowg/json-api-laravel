<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereHas;

final class KeysAlbumResource extends AbstractResource
{
    public static string $type = 'albums';

    public function fields(): array
    {
        return [Id::make()->numeric(), Str::make('name'), HasMany::make('tracks', 'tracks')];
    }

    public function filters(): array
    {
        return [
            Where::make('playlistName', 'name')->through('tracks.playlists'),
            WhereHas::make('listed', 'playlists')->through('tracks'),
        ];
    }
}
