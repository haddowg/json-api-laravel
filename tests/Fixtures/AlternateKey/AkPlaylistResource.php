<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereMorph;

/**
 * Playlists, whose entries are link rows holding each entry's primary key, and whose
 * favourites a closure reads as pairs of the same kind.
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
            MorphToMany::make('favourites', ['ak-artists', 'ak-albums'])
                ->queriedBy(static fn(mixed $playlist, LinkRowQuery $query): CollectionResult => AkFavourites::page($playlist, $query))
                ->readOnly(),
        ];
    }

    public function filters(): array
    {
        return [WhereMorph::make('entry', 'entries')];
    }
}
