<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;

/**
 * Pins of labels only, declaring pairs of alternate keys although labels have none.
 */
final class AkLabelPinResource extends AbstractResource
{
    public static string $type = 'ak-label-pins';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            MorphTo::make('item', ['ak-labels'])
                ->identifiedByColumns(type: 'item_type', id: 'item_id')
                ->storesAlternateKeys()
                ->nullable(),
        ];
    }
}
