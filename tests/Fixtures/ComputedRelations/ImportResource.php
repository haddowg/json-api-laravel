<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * Every relation is computed from a relation the closure reads as a property, so on Eloquent the
 * read happens inside the closure. Each closure counts its calls in {@see $calls}. `secret` is
 * withheld from import 2 ({@see ImportPolicy}).
 */
#[AsJsonApiResource(readOnly: true, policy: ImportPolicy::class)]
final class ImportResource extends AbstractResource
{
    public static string $type = 'imports';

    /**
     * @var array<string, int>
     */
    public static array $calls = [];

    public function fields(): array
    {
        return [
            Id::make()->build(),
            Str::make('title'),
            BelongsTo::make('creator', 'accounts')
                ->extractUsing(static function (Import|ImportRecord $import): Account|AccountRecord|null {
                    self::count('creator');

                    return $import->createdBy;
                })
                ->identifierMeta(
                    static fn(Import|ImportRecord $import, Account|AccountRecord $account): array => ['name' => $account->name],
                    fields: [Str::make('name')],
                ),
            HasMany::make('entries', 'entries')
                ->withData()
                ->withoutPagination()
                ->countable()
                ->extractUsing(static function (Import|ImportRecord $import): iterable {
                    self::count('entries');

                    return $import->lines;
                }),
            // Computed and lazy: its closure runs only when a document asks for the value.
            HasMany::make('recent', 'entries')
                ->withoutRelationshipEndpoint()
                ->extractUsing(static function (Import|ImportRecord $import): iterable {
                    self::count('recent');

                    return $import->lines;
                }),
            HasOne::make('keeper', 'accounts')
                ->extractUsing(static function (Import|ImportRecord $import): Account|AccountRecord|null {
                    self::count('keeper');

                    return $import->createdBy;
                }),
            // No endpoint, so no link: its data is all there is to render.
            HasMany::make('unlinked', 'entries')
                ->withoutPagination()
                ->withoutRelatedEndpoint()
                ->withoutRelationshipEndpoint()
                ->extractUsing(static function (Import|ImportRecord $import): iterable {
                    self::count('unlinked');

                    return $import->lines;
                }),
            // Linkage on every read, in descending label order, read through the provider.
            HasMany::make('sortedEntries', 'entries')
                ->withData()
                ->withoutPagination()
                ->countable()
                ->defaultSort(new SortDirective(SortByField::make('label'), descending: true))
                ->extractUsing(static function (Import|ImportRecord $import): iterable {
                    self::count('sortedEntries');

                    return $import->lines;
                }),
            // Paginated with the default paginator, so its linkage is cut to a first page.
            HasMany::make('pagedEntries', 'entries')
                ->extractUsing(static function (Import|ImportRecord $import): iterable {
                    self::count('pagedEntries');

                    return $import->lines;
                }),
            BelongsTo::make('auditor', 'auditors')
                ->extractUsing(static function (Import|ImportRecord $import): Account|AccountRecord|null {
                    self::count('auditor');

                    return $import->auditor;
                }),
            BelongsTo::make('secret', 'accounts')
                ->security(read: 'readSecret')
                ->extractUsing(static function (Import|ImportRecord $import): Account|AccountRecord|null {
                    self::count('secret');

                    return $import->createdBy;
                }),
        ];
    }

    private static function count(string $relation): void
    {
        self::$calls[$relation] = (self::$calls[$relation] ?? 0) + 1;
    }
}
