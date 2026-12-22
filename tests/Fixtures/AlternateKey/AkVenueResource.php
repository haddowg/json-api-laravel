<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;

/**
 * Venues, whose id is an encoded form of their `code` alternate key.
 */
final class AkVenueResource extends AbstractResource
{
    public static string $type = 'ak-venues';

    public function fields(): array
    {
        return [
            Id::make('code')->encodeUsing(new AkVenueCodeEncoder()),
            Str::make('name'),
        ];
    }

    public function filters(): array
    {
        return [WhereIdIn::make()];
    }

    public function getType(mixed $object): string
    {
        return $object instanceof AkVenue || $object instanceof AkVenueRecord ? static::$type : '';
    }
}
