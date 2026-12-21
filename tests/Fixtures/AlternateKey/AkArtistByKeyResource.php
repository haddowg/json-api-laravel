<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * The same artists, keyed on the wire by their primary key, so one model serves two types.
 */
final class AkArtistByKeyResource extends AbstractResource
{
    public static string $type = 'ak-artists-by-key';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }

    public function getType(mixed $object): string
    {
        return $object instanceof AkArtist ? static::$type : '';
    }
}
