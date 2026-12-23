<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereHas;

/**
 * Albums, whose filters cross the inverse in the middle and at the end of a path.
 */
final class AlbumResource extends AbstractResource
{
    public static string $type = 'albums';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('tracks', 'tracks'),
        ];
    }

    public function filters(): array
    {
        return isset(InverseCatalog::$fields['tracks']) ? [] : [
            Where::make('playlistName', 'name')->through('tracks.playlists'),
            WhereHas::make('playlisted', 'playlists')->through('tracks'),
            Where::make('curatorName', 'name')->through('tracks.playlists.curator'),
        ];
    }
}
