<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\RenderedLinkage;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Wires `shelves` and `books` over the store `rendered_linkage.store` names: `eloquent` or
 * `memory`. Shelf 1 holds books 1 and 2, shelf 2 holds book 3.
 *
 * @internal
 */
final class RenderedLinkageServiceProvider extends ServiceProvider
{
    /**
     * Each book: id, title and its shelf.
     */
    public const array BOOKS = [[1, 'One', 1], [2, 'Two', 1], [3, 'Three', 2]];

    public const array SHELVES = [1 => 'Fiction', 2 => 'Poetry'];

    public function register(): void
    {
        JsonApi::register([ShelfResource::class, BookResource::class]);

        if (config('rendered_linkage.store') === 'memory') {
            $books = [];
            $shelves = [];
            foreach (self::SHELVES as $shelfId => $name) {
                $shelf = new ShelfRecord((string) $shelfId, $name);
                foreach (self::BOOKS as [$id, $title, $on]) {
                    if ($on === $shelfId) {
                        $book = new BookRecord((string) $id, $title);
                        $books[$book->id] = $book;
                        $shelf->books[] = $book;
                    }
                }
                $shelves[$shelf->id] = $shelf;
            }
            $identify = static fn(object $row): string => $row instanceof ShelfRecord || $row instanceof BookRecord ? $row->id : '';
            JsonApi::provider(new InMemoryDataProvider('shelves', $shelves, identify: $identify));
            JsonApi::provider(new InMemoryDataProvider('books', $books, identify: $identify));

            return;
        }

        JsonApi::provider(new EloquentDataProvider(['shelves' => Shelf::class, 'books' => Book::class]), priority: -128);
    }
}
