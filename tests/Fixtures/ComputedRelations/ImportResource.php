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
                ->withoutPagination()
                ->countable()
                ->extractUsing(static function (Import|ImportRecord $import): iterable {
                    self::count('entries');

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
