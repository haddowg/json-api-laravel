<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * A type serving every operation, related to one that serves no fetch-one.
 */
final class FoNoteResource extends AbstractResource
{
    public static string $type = 'foNotes';

    public function fields(): array
    {
        return [Id::make(), Str::make('body'), BelongsTo::make('stamp', 'foStamps')->nullable()];
    }
}
