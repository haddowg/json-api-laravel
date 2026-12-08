<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * Lazy computed to-manys that render their data without an include: a ledger's `lines` are
 * loaded on Eloquent, and the in-memory store reports every relation loaded. `pagedLines` is
 * paginated one to a page. Each closure counts its calls in {@see $calls}.
 */
#[AsJsonApiResource(readOnly: true)]
final class LedgerResource extends AbstractResource
{
    public static string $type = 'ledgers';

    /**
     * @var array<string, int>
     */
    public static array $calls = [];

    public function fields(): array
    {
        return [
            Id::make()->build(),
            Str::make('title'),
            HasMany::make('lines', 'entries')
                ->withoutPagination()
                ->extractUsing(static function (Ledger|ImportRecord $ledger): iterable {
                    self::$calls['lines'] = (self::$calls['lines'] ?? 0) + 1;

                    return $ledger->lines;
                }),
            HasMany::make('pagedLines', 'entries')
                ->storedAs('lines')
                ->paginate(PagePaginator::make()->withDefaultPerPage(1))
                ->extractUsing(static function (Ledger|ImportRecord $ledger): iterable {
                    self::$calls['pagedLines'] = (self::$calls['pagedLines'] ?? 0) + 1;

                    return $ledger->lines;
                }),
        ];
    }
}
