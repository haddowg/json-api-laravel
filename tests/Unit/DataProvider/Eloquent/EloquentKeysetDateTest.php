<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\DataProvider\Eloquent;

use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\BelongsToMany as BelongsToManyField;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentKeyset;
use haddowg\JsonApiLaravel\Tests\Eloquent\EloquentTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A cursor compares a date column in its stored form: a pivot column the pivot model casts, the
 * timestamps of a `withTimestamps()` join and a model's own timestamps. Every row falls on one
 * day, where the wire form compared as text puts them all before the boundary.
 *
 * @internal
 */
#[CoversClass(EloquentKeyset::class)]
final class EloquentKeysetDateTest extends EloquentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('kd_mixes', static fn(Blueprint $table) => $table->id());
        Schema::create('kd_songs', static function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
        Schema::create('kd_mix_song', static function (Blueprint $table): void {
            $table->unsignedBigInteger('mix_id');
            $table->unsignedBigInteger('song_id');
            $table->dateTime('added_at');
            $table->timestamps();
        });
        DB::table('kd_mixes')->insert(['id' => 1]);
        foreach ([1 => '08:00:00', 2 => '09:00:00', 3 => '10:00:00'] as $id => $time) {
            $at = '2026-01-01 ' . $time;
            DB::table('kd_songs')->insert(['id' => $id, 'created_at' => $at]);
            DB::table('kd_mix_song')->insert(['mix_id' => 1, 'song_id' => $id, 'added_at' => $at, 'created_at' => $at]);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function columns(): iterable
    {
        yield 'a cast pivot column' => ['castSongs', 'pivot.added_at'];
        yield 'a pivot timestamp' => ['stampedSongs', 'pivot.created_at'];
        yield 'the model\'s timestamp' => ['castSongs', 'created_at'];
    }

    #[Test]
    #[DataProvider('columns')]
    public function aCursorPageStartsAfterItsBoundary(string $method, string $column): void
    {
        foreach (['at' => ['1', '2', '3'], '-at' => ['3', '2', '1']] as $sort => $expected) {
            $seen = [];
            $after = null;
            do {
                $page = $this->page($method, $column, $sort, $after);
                foreach ($page->items as $song) {
                    self::assertInstanceOf(KdSong::class, $song);
                    $seen[] = (string) $song->id;
                }
                $after = $page->cursorAfter;
            } while ($page->hasMore && \count($seen) < 5);

            self::assertSame($expected, $seen);
        }
    }

    /**
     * @return CursorCollectionResult<object>
     */
    private function page(string $method, string $column, string $sort, ?string $after): CursorCollectionResult
    {
        $boundary = $after !== null ? (new CursorCodec())->decode($after, 'page[after]') : null;
        $page = (new EloquentDataProvider(['mixes' => KdMix::class, 'songs' => KdSong::class]))->fetchRelatedPivotCollection(
            'songs',
            KdMix::query()->findOrFail(1),
            BelongsToManyField::make('songs', 'songs')->storedAs($method)->fields(Str::make('addedAt')->storedAs('added_at'))->build(),
            new CollectionCriteria(new QueryParameters([], [], [$sort], [], []), sorts: [SortByField::make('at', $column)], window: new CursorWindow(1, after: $boundary)),
            $this->createStub(JsonApiRequestInterface::class),
        );
        self::assertInstanceOf(CursorCollectionResult::class, $page);

        return $page;
    }
}

/**
 * @internal
 */
final class KdMix extends Model
{
    protected $table = 'kd_mixes';

    public $timestamps = false;

    /**
     * @return BelongsToMany<KdSong, $this, KdMixSong>
     */
    public function castSongs(): BelongsToMany
    {
        return $this->belongsToMany(KdSong::class, 'kd_mix_song', 'mix_id', 'song_id')->using(KdMixSong::class)->withPivot('added_at');
    }

    /**
     * @return BelongsToMany<KdSong, $this>
     */
    public function stampedSongs(): BelongsToMany
    {
        return $this->belongsToMany(KdSong::class, 'kd_mix_song', 'mix_id', 'song_id')->withPivot('added_at')->withTimestamps();
    }
}

/**
 * @property int $id
 *
 * @internal
 */
final class KdSong extends Model
{
    protected $table = 'kd_songs';
}

/**
 * @internal
 */
final class KdMixSong extends Pivot
{
    protected $table = 'kd_mix_song';

    /**
     * @var array<string, string>
     */
    protected $casts = ['added_at' => 'datetime'];
}
