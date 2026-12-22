<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * Curated albums: a constrained artist relation, credits with a pivot field, and picks over
 * a pivot holding the artists' alternate keys.
 */
final class AkCuratedAlbumResource extends AbstractResource
{
    public static string $type = 'ak-curated-albums';

    public function fields(): array
    {
        return [
            Id::make()->storedAs('identifier')->uuid(),
            Str::make('title'),
            BelongsTo::make('artist', 'ak-artists')->nullable(),
            BelongsToMany::make('picks', 'ak-artists')->withData(),
            BelongsToMany::make('credited', 'ak-artists')->withData()->fields(Str::make('role')->build()),
        ];
    }

    public function getType(mixed $object): string
    {
        return $object instanceof AkCuratedAlbum ? static::$type : '';
    }
}
