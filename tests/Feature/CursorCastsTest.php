<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApi\Pagination\CursorBoundary;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts\CursorCastsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts\HoldsCasts;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;

/**
 * A cursor walk sorted by a column of any cast visits each row once, in the order one page lists
 * them, forwards by `next` and back by `prev`, with ties and nulls. It runs over a model's columns
 * and a pivot model's.
 *
 * @internal
 */
#[Group('spec:pagination')]
final class CursorCastsTest extends Orchestra
{
    /**
     * Each row's rank by id: two ties and two nulls.
     */
    private const array RANKS = [1 => 6, 2 => 2, 3 => null, 4 => 1, 5 => 5, 6 => 4, 7 => 2, 8 => null, 9 => 3];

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
        $config->set('app.key', 'base64:' . \base64_encode(\str_repeat('k', 32)));
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        return [JsonApiServiceProvider::class, CursorCastsServiceProvider::class];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function columns(): iterable
    {
        foreach (HoldsCasts::COLUMNS as $column) {
            yield $column => [$column];
        }
    }

    #[Test]
    #[DataProvider('columns')]
    public function aWalkVisitsEveryRowOnceInOrder(string $column): void
    {
        $this->seedTracks();
        $paths = [];
        foreach (['', '-'] as $direction) {
            array_push(
                $paths,
                '/api/cc-tracks?sort=' . $direction . $column,
                '/api/cc-sets/1/tracks?sort=' . $direction . $column,
                '/api/cc-sets/1/relationships/tracks?sort=' . $direction . $column,
                '/api/cc-sets/1/tracks?sort=' . $direction . 'cue_' . $column,
                '/api/cc-sets/1/relationships/tracks?sort=' . $direction . 'cue_' . $column,
            );
        }

        self::assertSame([], $this->brokenWalks($paths));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function byteKeys(): iterable
    {
        yield 'read as they are' => ['cc-records'];
        yield 'read as an object' => ['cc-masters'];
    }

    #[Test]
    #[DataProvider('byteKeys')]
    public function aWalkOverAKeyOfBytesVisitsEveryRowOnce(string $type): void
    {
        Schema::create('cc_masters', static function (Blueprint $table): void {
            $table->binary('id', 16, fixed: true)->primary();
            $table->integer('rank');
        });
        // The first key is valid UTF-8, the rest aren't, and one starts as a marked value does.
        $ids = ['10000001-4343-4d55-1a6e-1f2d3c4b5a61', '01000001-4343-4d55-1a6e-1f2d3c4b5a61', 'f0000003-c3c3-4d55-9a6e-1f2d3c4b5a61', 'f0000001-c3c3-4d55-9a6e-1f2d3c4b5a61', 'f0000002-c3c3-4d55-9a6e-1f2d3c4b5a61'];
        foreach ($ids as $id) {
            DB::table('cc_masters')->insert(['id' => Uuid::fromString($id)->getBytes(), 'rank' => 1]);
        }
        \sort($ids);

        self::assertSame([$ids, $ids], $this->walk('/api/' . $type . '?sort=rank&page[size]=2'));
    }

    #[Test]
    public function anEncryptedColumnsCursorHoldsItsStoredTextAlone(): void
    {
        $this->seedTracks();

        $note = $this->boundary('/api/cc-tracks?sort=note&page[size]=1')['note'];
        self::assertIsString($note);
        $stored = \json_decode(\substr($note, 1), true);
        self::assertIsString($stored);
        self::assertSame(1, DB::table('cc_tracks')->where('note', $stored)->count());
        self::assertStringNotContainsString('note', $note);
    }

    /**
     * @return iterable<string, array{string, scalar, list<string>}>
     */
    public static function usableEarlierValues(): iterable
    {
        yield 'a flag' => ['live', false, ['5', '6', '1', '3', '8']];
        yield 'an amount the cast writes back' => ['fee', '10.00', ['5', '1', '3', '8']];
    }

    /**
     * @param list<string> $after
     */
    #[Test]
    #[DataProvider('usableEarlierValues')]
    public function anEarlierCursorThatNamesAStoredValueStillReads(string $column, string|int|float|bool $value, array $after): void
    {
        $this->seedTracks();

        [$ids] = $this->page($this->earlier($column, $value, $column === 'live' ? 9 : 6, false));
        \sort($ids);
        \sort($after);
        self::assertSame($after, $ids);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function staleEarlierValues(): iterable
    {
        yield 'an object\'s own text' => ['number', 'no. k2'];
        yield 'an array, which had none' => ['tags', null];
        yield 'a decrypted value' => ['note', 'note 2'];
        yield 'an accessor\'s value' => ['title', 'TRACK 2'];
        yield 'a value that isn\'t a marked one\'s' => ['title', "\u{1}{"];
        yield 'bytes that aren\'t base64' => ['title', "\u{2}*"];
    }

    #[Test]
    #[DataProvider('staleEarlierValues')]
    public function anEarlierCursorThatNamesNoStoredValueIsStale(string $column, ?string $value): void
    {
        $this->seedTracks();
        foreach ([false, true] as $descending) {
            $this->get($this->earlier($column, $value, 2, $descending), ['Accept' => 'application/vnd.api+json'])
                ->assertStatus(400)
                ->assertJsonPath('errors.0.code', 'CURSOR_STALE')
                ->assertJsonPath('errors.0.source.parameter', 'page[after]');
        }
    }

    #[Test]
    public function aStoredTextThatStartsAsAMarkedValueDoesIsWalkedPast(): void
    {
        $this->seedTracks();
        Schema::table('cc_tracks', static fn(Blueprint $table) => $table->text('label')->nullable());
        foreach ([1 => "\u{2}b", 2 => "\u{1}a", 3 => "\u{2}*"] as $id => $label) {
            DB::table('cc_tracks')->where('id', $id)->update(['label' => $label]);
        }

        $path = '/api/cc-tracks?sort=label&page[size]=';
        [$expected] = $this->page($path . '50');
        self::assertSame([$expected, $expected], $this->walk($path . '1'));
    }

    #[Test]
    public function aNonsenseCursorNeverFails(): void
    {
        $this->seedTracks();
        $values = [null, 'nonsense', '', 7, 1.5, '99999999999999999999', true, "a\0b", "\u{1}", "\u{1}[1]", "\u{1}\"x\"", "\u{2}*", "\u{2}eA=="];
        $problems = [];
        foreach (HoldsCasts::COLUMNS as $column) {
            foreach ($values as $value) {
                foreach ([true, false] as $descending) {
                    $status = $this->get($this->earlier($column, $value, 2, $descending), ['Accept' => 'application/vnd.api+json'])->getStatusCode();
                    if (!\in_array($status, [200, 400], true)) {
                        $problems[] = \sprintf('%s %s: %d', $column, \var_export($value, true), $status);
                    }
                }
            }
        }
        foreach ([null, 'nonsense', 1.5, "a\0b"] as $id) {
            $status = $this->get($this->earlier('plays', 7, $id, false), ['Accept' => 'application/vnd.api+json'])->getStatusCode();
            if (!\in_array($status, [200, 400], true)) {
                $problems[] = \sprintf('id %s: %d', \var_export($id, true), $status);
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * The path of the page after a cursor holding `$value` as the attribute gave it.
     */
    private function earlier(string $column, string|int|float|bool|null $value, string|int|float|null $id, bool $descending): string
    {
        $token = (new CursorCodec())->encode(new CursorBoundary([$column => $value, 'id' => $id], true, [$column => $descending, 'id' => $descending]));

        return '/api/cc-tracks?sort=' . ($descending ? '-' : '') . $column . '&page[after]=' . \rawurlencode($token);
    }

    /**
     * The values the cursor to the page after `$path` holds.
     *
     * @return array<string, mixed>
     */
    private function boundary(string $path): array
    {
        $next = $this->page($path)[1];
        self::assertIsString($next);
        \parse_str((string) \parse_url($next, \PHP_URL_QUERY), $query);
        $page = $query['page'] ?? null;
        self::assertIsArray($page);
        self::assertIsString($page['after'] ?? null);

        return (new CursorCodec())->decode($page['after'], 'page[after]')->values;
    }

    /**
     * What each of `$paths` lists page by page where it differs from one page of them all.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function brokenWalks(array $paths): array
    {
        $problems = [];
        foreach ($paths as $path) {
            [$expected] = $this->page($path . '&page[size]=50');
            self::assertCount(9, $expected, $path . ' ' . \implode(',', $expected));
            foreach ([1, 4] as $size) {
                [$walked, $back] = $this->walk($path . '&page[size]=' . $size);
                if ($walked !== $expected || $back !== $expected) {
                    $problems[] = \sprintf('%s by %d: %s and back %s, not %s', $path, $size, \implode(',', $walked), \implode(',', $back), \implode(',', $expected));
                }
            }
        }

        return $problems;
    }

    private function seedTracks(): void
    {
        Schema::create('cc_sets', static fn(Blueprint $table) => $table->id());
        Schema::create('cc_tracks', static function (Blueprint $table): void {
            $table->id();
            HoldsCasts::columns($table);
        });
        Schema::create('cc_cues', static function (Blueprint $table): void {
            $table->unsignedBigInteger('set_id');
            $table->unsignedBigInteger('track_id');
            HoldsCasts::columns($table);
        });
        DB::table('cc_sets')->insert(['id' => 1]);
        foreach (self::RANKS as $id => $rank) {
            DB::table('cc_tracks')->insert(['id' => $id, ...HoldsCasts::row($rank)]);
            DB::table('cc_cues')->insert(['set_id' => 1, 'track_id' => $id, ...HoldsCasts::row($rank)]);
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
        for ($next = $path; $next !== null && \count($walked) < 22;) {
            [$last, $next, $prev] = $this->page($next);
            $walked = [...$walked, ...$last];
        }
        $back = $last;
        while ($prev !== null && \count($back) < 22) {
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
