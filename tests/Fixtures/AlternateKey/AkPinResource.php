<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Filter\WhereMorph;

/**
 * Pins, whose item pair holds the item's alternate key.
 */
final class AkPinResource extends AbstractResource
{
    public static string $type = 'ak-pins';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            MorphTo::make('item', ['ak-artists', 'ak-albums', 'ak-labels', 'ak-venues'])
                ->identifiedByColumns(type: 'item_type', id: 'item_id')
                ->storesAlternateKeys()
                ->nullable(),
        ];
    }

    public function filters(): array
    {
        return [WhereMorph::make('item')];
    }
}
