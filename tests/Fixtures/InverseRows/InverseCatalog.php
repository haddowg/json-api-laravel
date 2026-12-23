<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\BelongsToManyBuilder;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\FieldBuilderInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\MorphToManyBuilder;
use haddowg\JsonApi\Resource\Field\PivotEdge;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\FilterBuilderInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Playlists linking tracks and episodes through rows, a listener curating each playlist, and
 * albums of tracks. Playlist 2 is private and playlist 4 deleted, which the Eloquent model's
 * global scopes hide and the in-memory store leaves out; row 7 points at no playlist.
 *
 * Track 1 is in playlists 1, 3, 5 and 6, twice in playlist 1, and in every hidden one. Track 2
 * is in 1 and 6, track 3 in none and track 4 only in the private one.
 */
final class InverseCatalog
{
    public const string EPISODE = '0f8fad5b-d9cb-469f-a165-70867728950e';

    public const string OTHER_EPISODE = '1f8fad5b-d9cb-469f-a165-70867728950f';

    /**
     * Replaces the fields of a type on every server, by type, for a test of a declaration.
     *
     * @var array<string, list<FieldInterface|FieldBuilderInterface>>
     */
    public static array $fields = [];

    /**
     * The filters of a type whose fields are replaced, by type.
     *
     * @var array<string, list<FilterInterface|FilterBuilderInterface>>
     */
    public static array $filters = [];

    /**
     * The sorts of a type whose fields are replaced, by type.
     *
     * @var array<string, list<SortInterface>>
     */
    public static array $sorts = [];

    /**
     * Replaces the playlists' `items` relation.
     */
    public static ?MorphToManyBuilder $rows = null;

    public static function reset(): void
    {
        self::$rows = null;
        self::$fields = [];
        self::$filters = [];
        self::$sorts = [];
    }

    /**
     * `playlists.items`, whose type map has two stored values for tracks, so a hook writes it.
     */
    public static function items(): MorphToManyBuilder
    {
        return self::bareItems()
            ->fields(
                Integer::make('position'),
                DateTime::make('addedAt')->storedAs('added_at')->readOnly(),
                // Withheld for the track named Beta, whichever end renders the link.
                Str::make('note')->nullable()->hidden(static fn(mixed $member): bool => \is_object($member) && ($member->title ?? null) === 'Beta'),
                Str::make('caption')->computedUsing(self::caption(...)),
            )
            ->positionedBy('position');
    }

    /**
     * Reads both ends of a link and its row. The forward relation's linkage renders without its
     * members, so the related end may be missing there.
     */
    private static function caption(PivotEdge $edge): string
    {
        $playlist = $edge->parent;
        $position = $edge->pivot['position'] ?? null;
        \assert(\is_object($playlist) && \is_int($position));

        return \sprintf('%s holds %s at %d', $playlist->name ?? '', \is_object($edge->related) ? $edge->related->title ?? '' : 'an unread item', $position);
    }

    /**
     * `playlists.items` with no pivot fields.
     */
    public static function bareItems(): MorphToManyBuilder
    {
        return MorphToMany::make('items', ['tracks', 'episodes'])
            ->through(PlaylistItem::class)
            ->identifiedByRows(owner: 'playlist', type: 'item_type', id: 'item_id', typeMap: ['track' => 'tracks', 'song' => 'tracks', 'episode' => 'episodes'])
            ->fillUsing(static fn(mixed $playlist): mixed => $playlist);
    }

    public static function playlists(): BelongsToManyBuilder
    {
        return BelongsToMany::make('playlists', 'playlists')->inverseOf('items')->countable();
    }

    /**
     * @return list<array{int, string, int, bool, bool}> id, name, listener id, private, deleted
     */
    public static function playlistRows(): array
    {
        return [
            [1, 'Focus', 1, false, false],
            [2, 'Private', 1, true, false],
            [3, 'Party', 2, false, false],
            [4, 'Deleted', 1, false, true],
            [5, 'Chill', 1, false, false],
            [6, 'Commute', 2, false, false],
        ];
    }

    /**
     * @return list<array{id: int, playlist_id: int, item_type: string, item_id: string, position: int, added_at: string, added_by_id: int, note: ?string}>
     */
    public static function itemRows(): array
    {
        $rows = [];
        foreach ([
            [1, 1, 'track', '1', 3, 3, 1, 'first'],
            [2, 2, 'track', '1', 1, 1, 1, 'hidden'],
            [3, 3, 'song', '1', 1, 1, 2, null],
            [4, 1, 'song', '1', 9, 9, 2, 'duplicate'],
            [5, 5, 'track', '1', 2, 2, 1, 'soft'],
            [6, 4, 'track', '1', 1, 1, 1, null],
            [7, 99, 'track', '1', 1, 1, 1, null],
            [8, 1, 'track', '2', 1, 1, 1, 'opener'],
            [9, 6, 'track', '2', 4, 4, 2, 'closer'],
            [10, 2, 'track', '4', 2, 2, 1, null],
            [11, 3, 'episode', \strtoupper(self::EPISODE), 2, 2, 1, 'upper'],
            [12, 5, 'episode', self::EPISODE, 1, 1, 1, 'lower'],
            [13, 6, 'track', '1', 5, 5, 1, 'drive'],
        ] as [$id, $playlist, $type, $item, $position, $day, $by, $note]) {
            $rows[] = ['id' => $id, 'playlist_id' => $playlist, 'item_type' => $type, 'item_id' => $item, 'position' => $position, 'added_at' => \sprintf('2026-01-%02d 08:00:00', $day), 'added_by_id' => $by, 'note' => $note];
        }

        return $rows;
    }

    /**
     * @return array<int, array{string, int}> title and album id by track id
     */
    public static function trackRows(): array
    {
        return [1 => ['Alpha', 1], 2 => ['Beta', 1], 3 => ['Gamma', 2], 4 => ['Delta', 2]];
    }

    /**
     * @return array<string, string>
     */
    public static function episodeRows(): array
    {
        return [self::EPISODE => 'Pilot', self::OTHER_EPISODE => 'Finale'];
    }

    public static function migrate(): void
    {
        self::drop();
        Schema::create('ir_listeners', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('ir_albums', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('ir_tracks', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('album_id');
        });
        Schema::create('ir_episodes', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('title');
        });
        Schema::create('ir_playlists', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('curator_id');
            $table->boolean('private')->default(false);
            $table->softDeletes();
        });
        // Its `id`, `name` and `title` clash with the columns of the models it links.
        Schema::create('ir_playlist_items', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('playlist_id');
            $table->string('item_type');
            $table->string('item_id');
            $table->integer('position');
            $table->dateTime('added_at');
            $table->unsignedBigInteger('added_by_id');
            $table->string('note')->nullable();
            $table->string('name')->default('a row, not a playlist');
        });

        foreach ([1 => 'Ada', 2 => 'Bix'] as $id => $name) {
            DB::table('ir_listeners')->insert(['id' => $id, 'name' => $name]);
        }
        foreach ([1 => 'One', 2 => 'Two'] as $id => $name) {
            DB::table('ir_albums')->insert(['id' => $id, 'name' => $name]);
        }
        foreach (self::trackRows() as $id => [$title, $album]) {
            DB::table('ir_tracks')->insert(['id' => $id, 'title' => $title, 'album_id' => $album]);
        }
        foreach (self::episodeRows() as $id => $title) {
            DB::table('ir_episodes')->insert(['id' => $id, 'title' => $title]);
        }
        foreach (self::playlistRows() as [$id, $name, $curator, $private, $deleted]) {
            DB::table('ir_playlists')->insert(['id' => $id, 'name' => $name, 'curator_id' => $curator, 'private' => $private, 'deleted_at' => $deleted ? '2026-01-01 00:00:00' : null]);
        }
        foreach (self::itemRows() as $row) {
            DB::table('ir_playlist_items')->insert($row);
        }
    }

    public static function drop(): void
    {
        foreach (['ir_playlist_items', 'ir_playlists', 'ir_episodes', 'ir_tracks', 'ir_albums', 'ir_listeners'] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
