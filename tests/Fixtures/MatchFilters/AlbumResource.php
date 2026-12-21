<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
final class AlbumResource extends AbstractResource
{
    public static string $type = 'mfAlbums';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            Str::make('archived')->nullable(),
            BelongsTo::make('label', 'mfLabels')->nullable(),
            BelongsTo::make('lead', 'mfTracks')->nullable(),
            HasMany::make('tracks', 'mfTracks'),
        ];
    }
}
