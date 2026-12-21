<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereAll;
use haddowg\JsonApi\Resource\Filter\WhereAny;
use haddowg\JsonApi\Resource\Filter\WhereColumn;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereMatches;
use haddowg\JsonApi\Resource\Filter\WhereNotNull;
use haddowg\JsonApi\Resource\Filter\WhereNull;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * Tracks filtered by `WhereMatches` toggles and `WhereColumn` comparisons, on their own
 * columns and on their album's and its label's.
 */
#[AsJsonApiResource(readOnly: true)]
final class TrackResource extends AbstractResource
{
    public static string $type = 'mfTracks';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            Integer::make('mix')->nullable(),
            Integer::make('master')->nullable(),
            BelongsTo::make('album', 'mfAlbums')->nullable(),
            BelongsTo::make('previous', 'mfTracks')->nullable(),
            BelongsTo::make('original', 'mfTracks')->nullable(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereColumn::make('mix', '<>', 'master', 'unmastered'),
            WhereColumn::make('title', '>', 'name', 'afterLabel')->through('album.label'),
            WhereColumn::make('title', '<', 'name', 'beforeLabel')->through('album.label'),
            // The label's imprint is its name, stored in the same column.
            WhereColumn::make('title', '>', 'imprint', 'afterImprint')->through('album.label'),
            // Each path comes back to the tracks table, on its second hop and on its first.
            WhereColumn::make('title', '=', 'title', 'namedAsLead')->through('album.lead'),
            WhereColumn::make('title', '>', 'title', 'afterPrevious')->through('previous'),
            // Two relations compare the related tracks, as their foreign keys do.
            WhereColumn::make('previous', '=', 'original', 'followsOriginal'),
            WhereColumn::make('previous', '<>', 'original', 'awayFromOriginal'),
            WhereMatches::make('orphaned', [WhereNull::make('orphan', 'album_id')]),
            WhereAny::make('orphanedOr', WhereMatches::make('orphanedToggle', [WhereNull::make('orphan', 'album_id')])),
            WhereMatches::make('remixed', [WhereColumn::make('mix', '!=', 'master')]),
            WhereMatches::make('archivedAlbum', [WhereNotNull::make('archived', 'archived')->through('album')]),
            WhereMatches::make('labelVisible', [WhereHas::make('labelled', 'label')->through('album')]),
            WhereMatches::make('namedAfterLabel', [WhereColumn::make('title', '>', 'name')->through('album.label')]),
            WhereMatches::make('leadTrack', [WhereColumn::make('title', '=', 'title')->through('album.lead')]),
            // Eloquent-only: the in-memory witness refuses it.
            WhereMatches::make('mixedLate', [new MixedAfterTake(1)]),
            WhereMatches::make('blueOrOrphan', [
                WhereAny::make(
                    'either',
                    WhereAll::make('blue', Where::make('blueTitle', 'title')->through('album')->fixed('Kind of Blue'), WhereNotNull::make('mixed', 'mix')),
                    WhereNull::make('orphan', 'album_id'),
                ),
            ]),
        ];
    }
}
