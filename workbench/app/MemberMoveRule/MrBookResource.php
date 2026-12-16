<?php

declare(strict_types=1);

namespace Workbench\App\MemberMoveRule;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * `mr-books`. A book never changes `shelf`, `featuredOn`, `stockShelf` or `pickOf` once set, and
 * changes `borrower` unless the request carries `X-Locked: 1`.
 */
final class MrBookResource extends AbstractResource
{
    public static string $type = 'mr-books';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            BelongsTo::make('shelf', 'mr-shelves')->nullable()->cannotReplace(),
            BelongsTo::make('borrower', 'mr-shelves')->nullable()
                ->cannotReplace(static fn(mixed $book, JsonApiRequestInterface $request): bool => $request->getHeaderLine('X-Locked') === '1'),
            BelongsTo::make('featuredOn', 'mr-shelves')->nullable()->cannotReplace(),
            BelongsTo::make('stockShelf', 'mr-shelves')->nullable()->cannotReplace(),
            BelongsTo::make('pickOf', 'mr-shelves')->nullable()->cannotReplace(),
        ];
    }
}
