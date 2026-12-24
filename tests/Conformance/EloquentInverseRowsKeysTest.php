<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\StoredKey;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\IdKinds\IdKinds;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\InverseRowsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\KeyedBookResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\KeyedWriterResource;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * An inverse relation matches a link row holding its member's key in any form: as stored, as
 * its wire id or in the other case, under every kind of key, and by the alternate key when the
 * rows hold that.
 *
 * Book `b1` pins writer `w1` by its wire id. Book `b2` pins `w1` three times, by its stored key,
 * its wire id and again, so it is listed once from the first row. Book `b3` pins `w2`.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentInverseRowsKeysTest extends Orchestra
{
    private const string MEDIA_TYPE = 'application/vnd.api+json';

    /**
     * @var array{kind: string, alternate: ?string}
     */
    private array $keys = ['kind' => 'int', 'alternate' => null];

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('inverse_rows.resources', [KeyedWriterResource::class, KeyedBookResource::class]);
        $config->set('inverse_rows.alternate', $this->keys['alternate']);
        $config->set('id_kinds.kind', $this->keys['kind']);
        $config->set('jsonapi.base_uri', 'http://localhost/api');
        $config->set('app.debug', true);
        $config->set('jsonapi.openapi.cache_path', \sys_get_temp_dir() . '/jsonapi-artifacts-' . \uniqid());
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

        return [JsonApiServiceProvider::class, InverseRowsServiceProvider::class];
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function keyKinds(): iterable
    {
        foreach (IdKinds::KINDS as $kind) {
            yield $kind => [$kind, null];
        }
        yield 'an alternate key, the rows holding the primary key' => ['int', 'rendered'];
        yield 'an alternate key the rows hold' => ['int', 'stored'];
        yield 'an alternate key over uuid primary keys' => ['uuid', 'rendered'];
    }

    #[Test]
    #[DataProvider('keyKinds')]
    public function everyFormOfAKeyMatches(string $kind, ?string $alternate): void
    {
        if ($kind === 'binary' && \getenv('JSONAPI_TEST_DB') === 'pgsql') {
            self::markTestSkipped('Eloquent can neither bind nor read a 16-byte key in a PostgreSQL bytea column.');
        }
        $this->keys = ['kind' => $kind, 'alternate' => $alternate];
        $this->refreshApplication();
        $this->seedPins();

        $writer = static fn(string $ref, string $name): string => $alternate !== null ? $name : IdKinds::wire($ref);
        [$ada, $bronte] = [$writer('w1', 'Ada'), $writer('w2', 'Bronte')];
        [$first, $second, $third] = [IdKinds::wire('b1'), IdKinds::wire('b2'), IdKinds::wire('b3')];

        foreach (['/pinnedIn', '/relationships/pinnedIn'] as $path) {
            $data = $this->read('/api/ikWriters/' . $ada . $path);
            self::assertSame([$first, $second], \array_column($data, 'id'), $path);
            self::assertSame([['pivot' => ['row' => 1]], ['pivot' => ['row' => 2]]], \array_column($data, 'meta'), $path);
        }

        $page = $this->read('/api/ikWriters?sort=label&include=pinnedIn');
        self::assertSame(
            [[$first, $second], [$third], []],
            \array_map(static fn(array $row): array => \array_column((array) \data_get($row, 'relationships.pinnedIn.data'), 'id'), $page),
        );
        self::assertSame([2, 1, 0], \array_map(
            static fn(array $row): mixed => \data_get($row, 'relationships.pinnedIn.meta.total'),
            $this->read('/api/ikWriters?sort=label&withCount=pinnedIn'),
        ));
        $windowed = $this->read('/api/ikWriters?sort=label&include=pinnedIn&relatedQuery[pinnedIn][sort]=-title');
        self::assertSame([[$second, $first], [$third], []], \array_map(static fn(array $row): array => \array_column((array) \data_get($row, 'relationships.pinnedIn.data'), 'id'), $windowed));

        self::assertSame([$ada, $bronte], \array_column($this->read('/api/ikWriters?sort=label&filter[pinned]=1'), 'id'));
        self::assertSame([$writer('w3', 'Cleo')], \array_column($this->read('/api/ikWriters?filter[unpinned]=1'), 'id'));
        self::assertSame([$ada], \array_column($this->read('/api/ikWriters?filter[pinnedTitle]=Emma'), 'id'));
        self::assertSame([$bronte], \array_column($this->read('/api/ikWriters?filter[pinnedTitle]=Ulysses'), 'id'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function read(string $uri): array
    {
        $response = $this->get($uri, ['Accept' => self::MEDIA_TYPE . '; profile="https://haddowg.github.io/json-api/profiles/relationship-queries/ https://haddowg.github.io/json-api/profiles/countable/"']);
        self::assertSame(200, $response->getStatusCode(), $uri . ' ' . \json_encode($response->json('errors.0.detail')));
        $data = $response->json('data');
        self::assertIsArray($data);

        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    private function seedPins(): void
    {
        StoredKey::forgetColumnTypes();
        $drop = static function (): void {
            foreach (['ik_pins', 'ik_books', 'ik_writers'] as $table) {
                Schema::dropIfExists($table);
            }
        };
        $drop();
        $this->beforeApplicationDestroyed($drop);

        $key = static fn(Blueprint $table, string $column): ColumnDefinition => match (IdKinds::kind()) {
            'int', 'prefix' => $table->unsignedBigInteger($column),
            'uuid' => $table->uuid($column),
            'ulid' => $table->ulid($column),
            'binary' => $table->binary($column, 16, fixed: true),
            default => $table->string($column, 64),
        };
        foreach (['ik_writers' => 'name', 'ik_books' => 'title'] as $name => $label) {
            Schema::create($name, static function (Blueprint $table) use ($key, $label): void {
                IdKinds::integerKeys() ? $table->bigIncrements('id') : $key($table, 'id')->primary();
                $table->string($label);
            });
        }
        Schema::create('ik_pins', static function (Blueprint $table) use ($key): void {
            $table->increments('id');
            $key($table, 'book_id');
            $table->string('pin_type');
            $table->string('pin_id');
        });

        foreach (['w1' => 'Ada', 'w2' => 'Bronte', 'w3' => 'Cleo'] as $ref => $name) {
            DB::table('ik_writers')->insert(['id' => IdKinds::stored($ref), 'name' => $name]);
        }
        foreach (['b1' => 'Dune', 'b2' => 'Emma', 'b3' => 'Ulysses'] as $ref => $title) {
            DB::table('ik_books')->insert(['id' => IdKinds::stored($ref), 'title' => $title]);
        }

        // A text column of MySQL refuses raw bytes, so a binary key's row holds it in capitals.
        $stored = IdKinds::kind() === 'binary' && DB::connection()->getDriverName() === 'mysql' ? \strtoupper(IdKinds::wire('w1')) : (string) IdKinds::stored('w1');
        $byAlternate = $this->keys['alternate'] === 'stored';
        foreach ([
            ['b1', $byAlternate ? 'Ada' : IdKinds::wire('w1')],
            ['b2', $byAlternate ? 'Ada' : $stored],
            ['b2', $byAlternate ? 'Ada' : IdKinds::wire('w1')],
            ['b2', $byAlternate ? 'Ada' : \strtoupper(IdKinds::wire('w1'))],
            ['b3', $byAlternate ? 'Bronte' : IdKinds::wire('w2')],
        ] as [$book, $held]) {
            DB::table('ik_pins')->insert(['book_id' => IdKinds::stored($book), 'pin_type' => 'ikWriters', 'pin_id' => $held]);
        }
    }
}
