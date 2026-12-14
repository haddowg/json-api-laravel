<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * A writable `drafts` type whose persister is transactional, kept out of Atomic Operations
 * batches by `atomic: false`.
 */
#[AsJsonApiResource(atomic: false)]
final class DraftResource extends AbstractResource
{
    public static string $type = 'drafts';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title')->required(),
        ];
    }
}
