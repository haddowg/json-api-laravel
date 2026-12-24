<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApi\Pagination\CursorBoundary;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes\CursorTimesServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes\HoldsTimes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A cursor walk sorted by any date, time, timestamp or interval column visits each row once, in
 * the order one page lists them, forwards by `next` and back by `prev`. It runs over a model's
 * columns and a pivot model's, with several rows on one day, ties and nulls, in two time zones.
 *
 * @internal
 */
#[Group('spec:pagination')]
final class CursorTimesTest extends Orchestra
{
    /**
     * Each track's instant, by id: five within a day, two of them equal, one the day after, and
     * two null.
     */
    private const array INSTANTS = [
        1 => '2026-03-01 18:30:00',
        2 => '2026-03-01 09:15:10',
        3 => null,
        4 => '2026-03-01 09:15:09',
        5 => '2026-03-02 08:00:00',
        6 => '2026-03-01 23:59:59',
        7 => '2026-03-01 09:15:10',
        8 => null,
    ];

    private string $zone = 'UTC';

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.base_uri', 'http://localhost/api');
        $config->set('jsonapi.openapi.cache_path', \sys_get_temp_dir() . '/jsonapi-artifacts-' . \uniqid());
        $config->set('app.debug', true);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        return [JsonApiServiceProvider::class, CursorTimesServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->zone = \date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        \date_default_timezone_set($this->zone);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function columns(): iterable
    {
        foreach (HoldsTimes::COLUMNS as $column) {
            yield $column => [$column];
        }
    }

    #[Test]
    #[DataProvider('columns')]
    public function aWalkVisitsEveryRowOnceInOrder(string $column): void
    {
        $this->seedTracks();
        $problems = [];
        foreach (['UTC', 'Asia/Kolkata'] as $zone) {
            \date_default_timezone_set($zone);
            foreach (['', '-'] as $direction) {
                foreach ([
                    '/api/ct-tracks?sort=' . $direction . $column,
                    '/api/ct-sets/1/tracks?sort=' . $direction . $column,
                    '/api/ct-sets/1/relationships/tracks?sort=' . $direction . $column,
                    '/api/ct-sets/1/tracks?sort=' . $direction . 'cue_' . $column,
                    '/api/ct-sets/1/relationships/tracks?sort=' . $direction . 'cue_' . $column,
                ] as $path) {
                    [$expected] = $this->page($path . '&page[size]=50');
                    self::assertCount(8, $expected, $path . ' ' . \implode(',', $expected));
                    foreach ([1, 3] as $size) {
                        [$walked, $back] = $this->walk($path . '&page[size]=' . $size);
                        if ($walked !== $expected) {
                            $problems[] = \sprintf('%s %s by %d: %s, not %s', $zone, $path, $size, \implode(',', $walked), \implode(',', $expected));
                        } elseif ($back !== $expected) {
                            $problems[] = \sprintf('%s %s back by %d: %s, not %s', $zone, $path, $size, \implode(',', $back), \implode(',', $expected));
                        }
                    }
                }
            }
        }

        self::assertSame([], $problems);
    }

    #[Test]
    public function aCursorHoldingADateInIsoFormStillReads(): void
    {
        $this->seedTracks();
        $boundary = new CursorBoundary(['at' => '2026-03-01T09:15:10.000000+00:00', 'id' => 2], true, ['at' => false, 'id' => false]);

        [$ids] = $this->page('/api/ct-tracks?sort=at&page[size]=50&page[after]=' . \rawurlencode((new CursorCodec())->encode($boundary)));

        self::assertSame(['7', '1', '6', '5', '3', '8'], $ids);
    }

    private function seedTracks(): void
    {
        Schema::create('ct_sets', static fn(Blueprint $table) => $table->id());
        $times = static function (Blueprint $table): void {
            foreach (HoldsTimes::COLUMNS as $column) {
                $table->string($column)->nullable();
            }
            $table->string('updated_at')->nullable();
        };
        Schema::create('ct_tracks', static function (Blueprint $table) use ($times): void {
            $table->id();
            $times($table);
        });
        Schema::create('ct_cues', static function (Blueprint $table) use ($times): void {
            $table->unsignedBigInteger('set_id');
            $table->unsignedBigInteger('track_id');
            $times($table);
        });
        DB::table('ct_sets')->insert(['id' => 1]);
        foreach (self::INSTANTS as $id => $at) {
            DB::table('ct_tracks')->insert(['id' => $id, ...HoldsTimes::row($at)]);
            DB::table('ct_cues')->insert(['set_id' => 1, 'track_id' => $id, ...HoldsTimes::row($at)]);
        }
    }

    /**
     * The ids from the page at `$path` on by `next`, and those from the last page back by
     * `prev`, both in the order listed.
     *
     * @return array{list<string>, list<string>}
     */
    private function walk(string $path): array
    {
        $walked = [];
        $last = [];
        $prev = null;
        for ($next = $path; $next !== null && \count($walked) < 20;) {
            [$last, $next, $prev] = $this->page($next);
            $walked = [...$walked, ...$last];
        }
        $back = $last;
        while ($prev !== null && \count($back) < 20) {
            [$ids, , $prev] = $this->page($prev);
            $back = [...$ids, ...$back];
        }

        return [$walked, $back];
    }

    /**
     * @return array{list<string>, ?string, ?string} the page's ids, its next page and its previous one
     */
    private function page(string $path): array
    {
        $response = $this->get($path, ['Accept' => 'application/vnd.api+json']);
        if ($response->getStatusCode() !== 200) {
            $detail = $response->json('errors.0.detail');

            return [['status ' . $response->getStatusCode() . ' ' . (\is_string($detail) ? $detail : '')], null, null];
        }
        $data = $response->json('data');
        self::assertIsArray($data);
        /** @var list<string> $ids */
        $ids = \array_column($data, 'id');
        $link = static function (string $name) use ($response): ?string {
            $href = $response->json('links.' . $name . '.href') ?? $response->json('links.' . $name);

            return \is_string($href) ? $href : null;
        };

        return [$ids, $link('next'), $link('prev')];
    }
}
