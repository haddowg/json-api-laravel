<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\LinkRows\Board;
use Workbench\App\Models\BoardItem;
use Workbench\App\Providers\LinkRowsInMemoryServiceProvider;

/**
 * {@see HookedLinkRowsConformanceTestCase} against the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryHookedLinkRowsConformanceTest extends HookedLinkRowsConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return LinkRowsInMemoryServiceProvider::class;
    }

    protected function storeItem(string $board, string $type, int $id): void
    {
        $stored = $this->app?->make(DataProviderRegistry::class)->forType('hooked-boards')->fetchOne('hooked-boards', $board);
        self::assertInstanceOf(Board::class, $stored);
        $stored->boardItems[] = new BoardItem(['item_type' => $type, 'item_id' => $id, 'position' => 0]);
    }
}
