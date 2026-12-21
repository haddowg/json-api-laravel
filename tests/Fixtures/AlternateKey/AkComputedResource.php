<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;

/**
 * Rows whose wire id is computed, with no encoder mapping it back to the primary key.
 */
final class AkComputedResource extends AbstractResource
{
    public static string $type = 'ak-computed';

    public function fields(): array
    {
        return [Id::make()->computed()->extractUsing(static fn(AkSlugged $row): string => 'row-' . $row->id)];
    }
}
