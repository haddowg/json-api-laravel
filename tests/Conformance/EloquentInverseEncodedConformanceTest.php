<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\StoredKey;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded\EncodedCatalog;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see InverseEncodedConformanceTestCase} against the Eloquent provider, on SQLite, or on the
 * database `JSONAPI_TEST_DB` names.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentInverseEncodedConformanceTest extends InverseEncodedConformanceTestCase
{
    protected function store(): string
    {
        return 'eloquent';
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $driver = \getenv('JSONAPI_TEST_DB');
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', match ($driver) {
            'mysql', 'pgsql' => [
                'driver' => $driver,
                'host' => '127.0.0.1',
                'port' => (int) \getenv('JSONAPI_TEST_DB_PORT'),
                'database' => 'jsonapi',
                'username' => $driver === 'mysql' ? 'root' : 'postgres',
                'password' => 'secret',
                'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
                'prefix' => '',
            ],
            default => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        StoredKey::forgetColumnTypes();
        EncodedCatalog::migrate();
    }

    protected function tearDown(): void
    {
        EncodedCatalog::drop();
        parent::tearDown();
    }

    #[Test]
    public function onlyATypeWithAnEncoderReadsTheEncodedIdsFirst(): void
    {
        self::assertCount(1, $this->rowReads('tunes?filter[mixed]=1'));
        self::assertCount(1, $this->rowReads('tunes?filter[unmixed]=1'));

        // One read of the encoded ids, then the page and its total.
        self::assertCount(3, $this->rowReads('clips?filter[mixtapeName]=Dawn'));
        // Two inverses in a row read theirs once each.
        self::assertCount(4, $this->rowReads('clips?filter[shelfName]=Open'));
        self::assertCount(3, $this->rowReads('reels?filter[shelfName]=Open'));
    }

    #[Test]
    public function theReadOfTheEncodedIdsLeavesOutTheKeysAndTheRowsOfOtherOwners(): void
    {
        [$sql, $bindings] = $this->rowReads('clips?filter[mixtapeName]=Dawn')[0];

        $held = \array_map(static fn(object $row): mixed => $row->item_id ?? null, DB::select($sql, $bindings));
        \sort($held);
        self::assertSame(['', '7-seven', '888888', 'clip-', 'clip-2', 'clip-999999', 'garbage'], $held);

        // The page binds the two ids that decode, one naming no clip, and none of the keys.
        [$page, $bound] = $this->rowReads('clips?filter[mixtapeName]=Dawn')[1];
        self::assertStringNotContainsString('CASE', $page);
        self::assertSame(['clip', 'cut', false, 'Dawn', '2', '999999'], $bound);
    }

    /**
     * The statements reading link rows that `$path` runs, each with its bindings.
     *
     * @return list<array{string, array<array-key, mixed>}>
     */
    private function rowReads(string $path): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->page($path);
        DB::disableQueryLog();

        $reads = [];
        foreach (DB::getQueryLog() as $query) {
            if (\preg_match('/ie_(mixtape|shelf)_items/', $query['query']) === 1) {
                $reads[] = [$query['query'], $query['bindings']];
            }
        }

        return $reads;
    }
}
