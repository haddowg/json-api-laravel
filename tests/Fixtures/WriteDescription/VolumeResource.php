<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteDescription;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * A type that opts out of its `self` link.
 *
 * @internal
 */
final class VolumeResource extends AbstractResource
{
    public static string $type = 'volumes';

    public function emitsSelfLink(): bool
    {
        return false;
    }

    public function fields(): array
    {
        return [
            Id::make()->example('v1'),
            Str::make('title')->example('Odes'),
        ];
    }
}
