<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\RenderedLinkage;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * Three views of a shelf's books. `books` and `openBooks` render their linkage eagerly, but a
 * caller {@see BookPolicy} won't let list books gets `books` as links alone, so only
 * `openBooks`, which declares a public read, always carries `data`. `lazyBooks` renders its
 * linkage only when loaded. `curatedBooks` is public too, while `staffBooks` is decided by the
 * `viewStaffBooks` ability {@see ShelfPolicy} defines, which a guest fails.
 *
 * @internal
 */
#[AsJsonApiResource(policy: ShelfPolicy::class)]
final class ShelfResource extends AbstractResource
{
    public static string $type = 'shelves';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('books', 'books')->withData(),
            HasMany::make('openBooks', 'books')->storedAs('books')->withData()->security(read: false),
            HasMany::make('lazyBooks', 'books')->storedAs('books'),
            HasMany::make('curatedBooks', 'books')->storedAs('books')->withData()->security(read: false),
            HasMany::make('staffBooks', 'books')->storedAs('books')->withData(),
        ];
    }
}
