<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * Playlists on the `admin` server, whose `items` relation reads only the rows stored as `song`
 * and shows another pivot field.
 */
#[AsJsonApiResource(server: 'admin', readOnly: true)]
final class AdminPlaylistResource extends AbstractResource
{
    public static string $type = 'playlists';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            MorphToMany::make('items', ['tracks'])
                ->through(PlaylistItem::class)
                ->identifiedByRows(owner: 'playlist', type: 'item_type', id: 'item_id', typeMap: ['song' => 'tracks'])
                ->fields(Integer::make('slot')->storedAs('position')),
        ];
    }
}
