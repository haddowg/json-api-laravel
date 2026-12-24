<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\StoredKey;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys\KeysCatalog;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see InverseKeysConformanceTestCase} against the Eloquent provider, on SQLite, or on MySQL
 * when `JSONAPI_TEST_DB` names it. Eloquent can't hold the mixes' 16-byte key on PostgreSQL.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentInverseKeysConformanceTest extends InverseKeysConformanceTestCase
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
        KeysCatalog::migrate();
    }

    protected function tearDown(): void
    {
        KeysCatalog::drop();
        parent::tearDown();
    }

    #[Test]
    public function pivotFiltersAndSortsReadOnlyTheRowTheOwnerIsListedWith(): void
    {
        // Playlist 1's other row is at position 9.
        self::assertSame(['1', '4'], $this->ids('/tracks/1/playlists?filter[minPosition]=2'));
        self::assertSame([], $this->ids('/tracks/1/playlists?filter[minPosition]=9'));
        self::assertSame(['2', '4', '1'], $this->ids('/tracks/1/playlists?sort=position'));
        self::assertSame(['1', '4', '2'], $this->ids('/tracks/1/relationships/playlists?sort=-position'));
        self::assertSame(['1', '2', '4'], $this->ids('/tracks/1/playlists?sort=curator,name'));

        $document = $this->read('/tracks?include=playlists&relatedQuery[playlists][filter][minPosition]=2&relatedQuery[playlists][sort]=-position&withCount=playlists');
        self::assertSame(['1', '4'], $this->idsIn($document, 'data', '0', 'relationships', 'playlists', 'data'));
        self::assertSame(2, $this->at($document, 'data', '0', 'relationships', 'playlists', 'meta', 'total'));
        $document = $this->read('/tracks?relatedQuery[playlists][filter][minPosition]=9&withCount=playlists');
        self::assertSame(0, $this->at($document, 'data', '0', 'relationships', 'playlists', 'meta', 'total'));
    }

    #[Test]
    public function aCursorPageWalksAPivotSort(): void
    {
        $first = $this->read('/tracks/1/pagedPlaylists?page[size]=2&sort=position');
        self::assertSame(['2', '4'], $this->idsIn($first));
        self::assertSame(['1'], $this->idsIn($this->read($this->href($first, 'next'))));
    }

    #[Test]
    public function aPageOfParentsCostsTheQueriesOfOne(): void
    {
        foreach (['/tracks', '/tracks?include=playlists', '/tracks?withCount=playlists', '/tracks?include=namedPlaylists', '/clips', '/clips?include=playlists', '/clips?withCount=playlists', '/clips?filter[inPlaylist]=1'] as $path) {
            $one = $this->queries($path . (\str_contains($path, '?') ? '&' : '?') . 'page[size]=1');
            self::assertSame($one, $this->queries($path), $path);
        }
    }

    private function queries(string $path): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->read($path);
        DB::disableQueryLog();

        // A table's schema is read once per process, on whichever request comes first.
        return \count(\array_filter(DB::getQueryLog(), static fn(array $query): bool => \preg_match('/sqlite_master|pragma_|information_schema|pg_/', $query['query']) !== 1));
    }
}
