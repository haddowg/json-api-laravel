<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteRefusals;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * A replaceable to-one and to-many into related-only types no provider serves, so only
 * the `notes` persister decides which write refusals the document offers.
 *
 * @internal
 */
final class NoteResource extends AbstractResource
{
    public static string $type = 'notes';

    public function fields(): array
    {
        return [
            Id::make()->example('n1'),
            Str::make('title')->example('Groceries'),
            BelongsTo::make('owner', 'owners')->nullable(),
            HasMany::make('labels', 'labels'),
        ];
    }
}
