<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;

/**
 * Rows keyed by `code` whose Id reads the default `id`, a column their table lacks.
 */
final class AkCodedResource extends AbstractResource
{
    public static string $type = 'ak-coded';

    public function fields(): array
    {
        return [Id::make()];
    }
}
