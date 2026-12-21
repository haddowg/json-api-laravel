<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

/**
 * The alternate-key types on Eloquent, plus artists served a second time keyed by their
 * primary key and curated albums whose relation methods constrain their rows or join on
 * the alternate key.
 */
final class AlternateKeyRelationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([
            AkArtistResource::class,
            AkAlbumResource::class,
            AkLabelResource::class,
            AkPlayResource::class,
            AkPinResource::class,
            AkPlaylistResource::class,
            AkReviewResource::class,
            AkVenueResource::class,
            AkPagedArtistResource::class,
            AkArtistByKeyResource::class,
            AkCuratedAlbumResource::class,
        ]);
        $models = AlternateKeyServiceProvider::MODELS + ['ak-artists-by-key' => AkArtist::class, 'ak-curated-albums' => AkCuratedAlbum::class];
        JsonApi::provider(new EloquentDataProvider($models), priority: -128);
        JsonApi::persister(new EloquentDataPersister($models), priority: -128);
    }

    /**
     * Creates and seeds the tables, the curated albums' pivots included.
     */
    public static function migrate(): void
    {
        AlternateKeyServiceProvider::migrate();
        Schema::create('ak_album_picks', static function (Blueprint $table): void {
            $table->unsignedInteger('album_id');
            $table->string('artist_identifier');
        });
        Schema::create('ak_album_credits', static function (Blueprint $table): void {
            $table->unsignedInteger('album_id');
            $table->unsignedInteger('artist_id');
            $table->string('role');
        });
        DB::table('ak_album_credits')->insert([
            ['album_id' => 1, 'artist_id' => 2, 'role' => 'producer'],
            ['album_id' => 1, 'artist_id' => 4, 'role' => 'mixer'],
            ['album_id' => 1, 'artist_id' => 3, 'role' => 'ghost'],
        ]);
    }
}
