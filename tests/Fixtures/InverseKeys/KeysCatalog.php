<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\InverseCatalog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * Four playlists, 3 of them private, and members keyed as the Symfony bundle's suite of the same
 * name keys them, so both answer alike:
 *
 * - Track 1 is in every playlist, twice in 1. Track 2 is in 3 and 4, track 3 only in 3, track 4
 *   in none, though an episode's row holds its key.
 * - Episode 1's rows hold its uuid in both cases, clip 1's its key and its wire id.
 */
final class KeysCatalog
{
    public const string EPISODE = '0190b6a0-7a3c-7def-8a11-c0ffee000001';

    public const string MIX = '0190b6a0-7a3c-7def-8a11-c0ffee000002';

    /**
     * @return array<string, list<array<string, mixed>>> rows by table
     */
    public static function rows(): array
    {
        $items = [];
        foreach ([
            [12, 1, 'song', '1', 9, 1, 'later'],
            [11, 1, 'track', '1', 3, 2, 'first'],
            [13, 2, 'song', '1', 1, 1, 'opener'],
            [14, 3, 'track', '1', 5, null, null],
            [15, 4, 'track', '1', 2, 1, null],
            [16, 3, 'track', '2', 1, null, null],
            [17, 4, 'track', '2', 7, null, 'kept from its track'],
            [18, 3, 'track', '3', 2, null, null],
            [19, 2, 'episode', '4', 4, null, null],
            [21, 1, 'episode', \strtoupper(self::EPISODE), 4, null, null],
            [22, 2, 'episode', self::EPISODE, 5, null, null],
            [23, 1, 'episode', self::EPISODE, 6, null, null],
            [31, 1, 'mix', self::MIX, 5, null, null],
            [32, 3, 'mix', self::MIX, 6, null, null],
            [41, 1, 'clip', '1', 7, null, null],
            [42, 2, 'clip', 'clip-1', 8, null, null],
            [43, 1, 'clip', 'clip-1', 8, null, null],
        ] as [$id, $playlist, $type, $item, $position, $by, $note]) {
            $items[] = ['id' => $id, 'playlist_id' => $playlist, 'item_type' => $type, 'item_id' => $item, 'position' => $position, 'added_at' => \sprintf('2026-01-0%d 09:00:00', $position), 'added_by_id' => $by ?? 0, 'note' => $note];
        }

        return [
            'ir_listeners' => [['id' => 1, 'name' => 'Zadie'], ['id' => 2, 'name' => 'Ada']],
            'ir_playlists' => [['id' => 1, 'name' => 'Alpha', 'curator_id' => 1, 'private' => false], ['id' => 2, 'name' => 'Bravo', 'curator_id' => 1, 'private' => false], ['id' => 3, 'name' => 'Covert', 'curator_id' => 1, 'private' => true], ['id' => 4, 'name' => 'Delta', 'curator_id' => 1, 'private' => false]],
            'ir_albums' => [['id' => 1, 'name' => 'Seen'], ['id' => 2, 'name' => 'Unseen']],
            'ir_tracks' => [['id' => 1, 'title' => 'One', 'album_id' => 1], ['id' => 2, 'title' => 'Two', 'album_id' => 1], ['id' => 3, 'title' => 'Three', 'album_id' => 2], ['id' => 4, 'title' => 'Four', 'album_id' => 2]],
            'ir_episodes' => [['id' => self::EPISODE, 'title' => 'Pilot']],
            'ir_mixes' => [['id' => Uuid::fromString(self::MIX)->getBytes(), 'title' => 'Night']],
            'ir_clips' => [['id' => 1, 'title' => 'Teaser'], ['id' => 2, 'title' => 'Trailer']],
            'ir_samples' => [['id' => 1, 'code' => 'kick', 'title' => 'Kick'], ['id' => 2, 'code' => '1', 'title' => 'Snare']],
            'ir_playlist_items' => $items,
            // Sample 1's primary key is the other sample's code.
            'ir_sample_entries' => [
                ['id' => 1, 'owner_id' => 1, 'kind' => 'loop', 'code' => 'kick', 'gain' => 1],
                ['id' => 2, 'owner_id' => 1, 'kind' => 'sample', 'code' => 'kick', 'gain' => 2],
                ['id' => 3, 'owner_id' => 2, 'kind' => 'sample', 'code' => 'kick', 'gain' => 3],
                ['id' => 4, 'owner_id' => 4, 'kind' => 'sample', 'code' => '1', 'gain' => 4],
            ],
        ];
    }

    public static function migrate(): void
    {
        self::drop();
        InverseCatalog::migrate();
        Schema::create('ir_mixes', static function (Blueprint $table): void {
            $table->binary('id', 16, fixed: true)->primary();
            $table->string('title');
        });
        Schema::create('ir_clips', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        Schema::create('ir_samples', static function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('title');
        });
        Schema::create('ir_sample_entries', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('kind');
            $table->string('code');
            $table->integer('gain');
        });
        foreach (self::rows() as $table => $rows) {
            DB::table($table)->delete();
            foreach ($rows as $row) {
                DB::table($table)->insert($row);
            }
        }
    }

    public static function drop(): void
    {
        foreach (['ir_sample_entries', 'ir_samples', 'ir_clips', 'ir_mixes'] as $table) {
            Schema::dropIfExists($table);
        }
        InverseCatalog::drop();
    }
}
