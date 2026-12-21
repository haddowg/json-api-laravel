<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;

/**
 * Rows keyed by their primary key, whose model names another route key.
 */
final class AkSluggedResource extends AbstractResource
{
    public static string $type = 'ak-slugged';

    public function fields(): array
    {
        return [Id::make()];
    }
}
