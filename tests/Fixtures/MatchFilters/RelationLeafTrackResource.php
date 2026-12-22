<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereAny;
use haddowg\JsonApi\Resource\Filter\WhereColumn;
use haddowg\JsonApi\Resource\Filter\WhereMatches;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * Tracks whose column comparisons reach through their album to its `lead`, a relation
 * rather than a stored column, alone, in a toggle and in a group's toggle. The filters are
 * declared only once `match_filters.relation_leaf` is set, so the routes can register first.
 */
#[AsJsonApiResource(readOnly: true)]
final class RelationLeafTrackResource extends AbstractResource
{
    public static string $type = 'mfLeafTracks';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            BelongsTo::make('album', 'mfAlbums')->nullable(),
            BelongsTo::make('previous', 'mfTracks')->nullable(),
        ];
    }

    public function filters(): array
    {
        if (config('match_filters.relation_leaf') !== true) {
            return [];
        }

        return [
            WhereColumn::make('previous', '=', 'lead', 'followsLead')->through('album'),
            WhereMatches::make('leadNext', [WhereColumn::make('previous', '=', 'lead')->through('album')]),
            WhereAny::make('either', WhereMatches::make('leadNextToggle', [WhereColumn::make('previous', '=', 'lead')->through('album')])),
        ];
    }
}
