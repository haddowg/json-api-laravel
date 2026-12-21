<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereMorph;

/**
 * Playlists, whose entries are link rows holding each entry's primary key.
 */
final class AkPlaylistResource extends AbstractResource
{
    public static string $type = 'ak-playlists';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('name'),
            MorphToMany::make('entries', ['ak-artists', 'ak-albums'])
                ->through(AkPlaylistEntry::class)
                ->identifiedByRows(owner: 'playlist', type: 'entry_type', id: 'entry_id'),
        ];
    }

    public function filters(): array
    {
        return [WhereMorph::make('entry', 'entries')];
    }
}
