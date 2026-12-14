<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * A `memos` type a batch may write, linking to the `drafts` a batch may not.
 */
#[AsJsonApiResource]
final class MemoResource extends AbstractResource
{
    public static string $type = 'memos';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title')->required(),
            BelongsTo::make('draft', 'drafts'),
        ];
    }
}
