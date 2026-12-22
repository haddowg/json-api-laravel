<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereColumn;
use haddowg\JsonApi\Resource\Filter\WhereMatches;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * Albums declaring column comparisons that can't run: one through a to-many, and three
 * naming a column the albums table doesn't have.
 */
#[AsJsonApiResource(readOnly: true)]
final class BrokenAlbumResource extends AbstractResource
{
    public static string $type = 'mfBrokenAlbums';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            BelongsTo::make('label', 'mfLabels')->nullable(),
            HasMany::make('tracks', 'mfTracks'),
        ];
    }

    public function filters(): array
    {
        return [
            WhereColumn::make('title', '=', 'title', 'sameTitle')->through('tracks'),
            WhereColumn::make('title', '=', 'subtitle', 'typo'),
            WhereMatches::make('typoToggle', [WhereColumn::make('headline', '<>', 'title')]),
            WhereColumn::make('caption', '=', 'name', 'typoThrough')->through('label'),
        ];
    }
}
