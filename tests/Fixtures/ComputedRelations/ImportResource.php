<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * Every relation is computed from an Eloquent relation the closure reads as a property, so the
 * read happens inside the closure. `creator` counts its closure's calls.
 */
#[AsJsonApiResource(readOnly: true)]
final class ImportResource extends AbstractResource
{
    public static string $type = 'imports';

    public static int $creatorCalls = 0;

    public function fields(): array
    {
        return [
            Id::make()->build(),
            Str::make('title'),
            BelongsTo::make('creator', 'accounts')
                ->extractUsing(static function (Import $import): ?Account {
                    ++self::$creatorCalls;

                    return $import->createdBy;
                })
                ->identifierMeta(
                    static fn(Import $import, Account $account): array => ['name' => $account->name],
                    fields: [Str::make('name')],
                ),
            HasMany::make('entries', 'entries')
                ->extractUsing(static fn(Import $import): iterable => $import->lines),
            BelongsTo::make('auditor', 'auditors')
                ->extractUsing(static fn(Import $import): ?Account => $import->auditor),
        ];
    }
}
