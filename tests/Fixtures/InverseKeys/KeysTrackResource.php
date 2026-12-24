<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;

/**
 * Tracks and the playlists that hold them: lazily, with their linkage, by name, by cursor,
 * and hidden, for a filter alone.
 */
final class KeysTrackResource extends AbstractResource
{
    public static string $type = 'tracks';

    public function fields(): array
    {
        $inverse = static fn(string $name): \haddowg\JsonApi\Resource\Field\BelongsToManyBuilder => BelongsToMany::make($name, 'playlists')->inverseOf('items');
        $playlists = $inverse('playlists')->countable();

        return [
            Id::make()->numeric(),
            Str::make('title')->sortable(),
            BelongsTo::make('album', 'albums'),
            config('inverse_keys.store') === 'memory' ? $playlists : $playlists->withSorts(SortByField::make('curator', 'name')->through('pivot.addedBy')),
            $inverse('linkedPlaylists')->withData(),
            $inverse('namedPlaylists')->defaultSort(new SortDirective(SortByField::make('name'), true)),
            $inverse('pagedPlaylists')->paginate(CursorPaginator::make()),
            $inverse('internalPlaylists')->hidden(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('inPlaylist', 'playlists'),
            WhereDoesntHave::make('unlisted', 'playlists'),
            Where::make('playlistName', 'name')->through('playlists'),
            WhereHas::make('internal', 'internalPlaylists'),
            WhereIdIn::make('playlists'),
        ];
    }
}
