<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * A type serving every operation.
 */
final class ClNoteResource extends AbstractResource
{
    public static string $type = 'clNotes';

    public function fields(): array
    {
        return [Id::make(), Str::make('body')];
    }
}
