<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the alternate-key types over the store `alternate_keys.store` names, `eloquent` or
 * `memory`, both seeded from {@see AkFixtures}. The in-memory stores leave the hidden artist
 * out, as the Eloquent scope does.
 */
final class AlternateKeyServiceProvider extends ServiceProvider
{
    /**
     * @var array<string, class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public const array MODELS = [
        'ak-artists' => AkArtist::class,
        'ak-albums' => AkAlbum::class,
        'ak-labels' => AkLabel::class,
        'ak-plays' => AkPlay::class,
        'ak-pins' => AkPin::class,
        'ak-playlists' => AkPlaylist::class,
        'ak-reviews' => AkReview::class,
        'ak-venues' => AkVenue::class,
        'ak-paged-artists' => AkArtist::class,
    ];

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
        ]);

        if (config('alternate_keys.store') !== 'memory') {
            JsonApi::provider(new EloquentDataProvider(self::MODELS), priority: -128);
            JsonApi::persister(new EloquentDataPersister(self::MODELS), priority: -128);

            return;
        }

        $this->registerInMemory();
    }

    /**
     * Creates and seeds the tables.
     */
    public static function migrate(): void
    {
        Schema::create('ak_artists', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('identifier')->unique();
            $table->string('name');
        });
        Schema::create('ak_labels', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
        });
        Schema::create('ak_albums', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('identifier')->unique();
            $table->string('title');
            $table->unsignedInteger('artist_id')->nullable();
            $table->string('label_id')->nullable();
        });
        Schema::create('ak_album_features', static function (Blueprint $table): void {
            $table->unsignedInteger('album_id');
            $table->unsignedInteger('artist_id');
        });
        Schema::create('ak_plays', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->unsignedInteger('album_id')->nullable();
        });
        Schema::create('ak_pins', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('item_type')->nullable();
            $table->string('item_id')->nullable();
        });
        Schema::create('ak_playlists', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('ak_playlist_entries', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('playlist_id');
            $table->string('entry_type');
            $table->string('entry_id');
        });
        Schema::create('ak_venues', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('code')->unique();
            $table->string('name');
        });
        Schema::create('ak_reviews', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('body');
            $table->unsignedInteger('artist_id')->nullable();
        });

        foreach (AkFixtures::artists() as [$id, $identifier, $name]) {
            DB::table('ak_artists')->insert(['id' => $id, 'identifier' => $identifier, 'name' => $name]);
        }
        foreach (AkFixtures::labels() as [$id, $name]) {
            DB::table('ak_labels')->insert(['id' => $id, 'name' => $name]);
        }
        foreach (AkFixtures::albums() as [$id, $identifier, $title, $artist, $label]) {
            DB::table('ak_albums')->insert(['id' => $id, 'identifier' => $identifier, 'title' => $title, 'artist_id' => $artist, 'label_id' => $label]);
        }
        foreach (AkFixtures::features() as $album => $artists) {
            foreach ($artists as $artist) {
                DB::table('ak_album_features')->insert(['album_id' => $album, 'artist_id' => $artist]);
            }
        }
        foreach (AkFixtures::plays() as [$id, $type, $subject, $album]) {
            DB::table('ak_plays')->insert(['id' => $id, 'subject_type' => $type, 'subject_id' => $subject, 'album_id' => $album]);
        }
        foreach (AkFixtures::pins() as [$id, $type, $item]) {
            DB::table('ak_pins')->insert(['id' => $id, 'item_type' => $type, 'item_id' => $item]);
        }
        foreach (AkFixtures::playlists() as [$id, $name, $entries]) {
            DB::table('ak_playlists')->insert(['id' => $id, 'name' => $name]);
            foreach ($entries as [$type, $entry]) {
                DB::table('ak_playlist_entries')->insert(['playlist_id' => $id, 'entry_type' => $type, 'entry_id' => $entry]);
            }
        }
        foreach (AkFixtures::venues() as [$id, $code, $name]) {
            DB::table('ak_venues')->insert(['id' => $id, 'code' => $code, 'name' => $name]);
        }
        foreach (AkFixtures::reviews() as [$id, $body, $artist]) {
            DB::table('ak_reviews')->insert(['id' => $id, 'body' => $body, 'artist_id' => $artist]);
        }
    }

    private function registerInMemory(): void
    {
        $artists = [];
        $artistsByKey = [];
        foreach (AkFixtures::artists() as [$id, $identifier, $name]) {
            $artistsByKey[$id] = new AkArtistRecord($identifier, $name);
            if ($name !== 'Hidden') {
                $artists[(string) AkFixtures::wireId('ak-artists', $id)] = $artistsByKey[$id];
            }
        }
        $labels = [];
        foreach (AkFixtures::labels() as [$id, $name]) {
            $labels[$id] = new AkLabelRecord($id, $name);
        }
        $albums = [];
        $albumsByKey = [];
        foreach (AkFixtures::albums() as [$id, $identifier, $title, $artist, $label]) {
            $record = new AkAlbumRecord($identifier, $title, $artist !== null ? $artistsByKey[$artist] : null, $label !== null ? $labels[$label] : null);
            foreach (AkFixtures::features()[$id] ?? [] as $featured) {
                $record->features[] = $artistsByKey[$featured];
            }
            if ($record->artist !== null) {
                $record->artist->albums[] = $record;
            }
            $albums[(string) AkFixtures::wireId('ak-albums', $id)] = $record;
            $albumsByKey[$id] = $record;
        }
        $plays = [];
        foreach (AkFixtures::plays() as [$id, $type, $subject, $album]) {
            // A pair holding a primary key holds the rendered id in memory.
            $plays[(string) $id] = new AkPlayRecord((string) $id, $type, $type !== null && $subject !== null ? AkFixtures::wireId($type, $subject) : null, $album !== null ? $albumsByKey[$album] : null);
        }
        $pins = [];
        foreach (AkFixtures::pins() as [$id, $type, $item]) {
            $pins[(string) $id] = new AkPinRecord((string) $id, $type, $item);
        }
        $playlists = [];
        foreach (AkFixtures::playlists() as [$id, $name, $entries]) {
            $playlists[(string) $id] = new AkPlaylistRecord((string) $id, $name, \array_map(
                static fn(array $entry): AkPlaylistEntryRecord => new AkPlaylistEntryRecord($entry[0], (string) AkFixtures::wireId($entry[0], $entry[1])),
                $entries,
            ));
        }
        $reviews = [];
        foreach (AkFixtures::reviews() as [$id, $body, $artist]) {
            // A foreign key holds the primary key, which in memory is the value the Id reads.
            $reviews[(string) $id] = new AkReviewRecord((string) $id, $body, $artist !== null ? AkFixtures::artists()[$artist - 1][1] : null);
        }

        $venues = [];
        foreach (AkFixtures::venues() as [$id, $code, $name]) {
            if ($name !== 'Hidden') {
                $venues[(string) AkFixtures::wireId('ak-venues', $id)] = new AkVenueRecord($code, $name);
            }
        }

        $coordinator = new InMemorySnapshotCoordinator();
        $identify = static fn(object $row): string => match (true) {
            $row instanceof AkArtistRecord, $row instanceof AkAlbumRecord => \haddowg\JsonApi\Resource\Field\StoredIdForms::comparable($row->identifier),
            $row instanceof AkVenueRecord => (new AkVenueCodeEncoder())->encode($row->code),
            $row instanceof AkLabelRecord, $row instanceof AkPlayRecord, $row instanceof AkPinRecord, $row instanceof AkPlaylistRecord, $row instanceof AkReviewRecord => $row->id,
            default => '',
        };
        $factories = [
            'ak-artists' => static fn(): object => new AkArtistRecord(),
            'ak-albums' => static fn(): object => new AkAlbumRecord(),
            'ak-labels' => static fn(): object => new AkLabelRecord(),
            'ak-plays' => static fn(): object => new AkPlayRecord(),
            'ak-pins' => static fn(): object => new AkPinRecord(),
            'ak-playlists' => static fn(): object => new AkPlaylistRecord(),
            'ak-reviews' => static fn(): object => new AkReviewRecord(),
            'ak-venues' => static fn(): object => new AkVenueRecord(),
        ];
        $providers = [];
        foreach (['ak-artists' => $artists, 'ak-albums' => $albums, 'ak-labels' => $labels, 'ak-plays' => $plays, 'ak-pins' => $pins, 'ak-playlists' => $playlists, 'ak-reviews' => $reviews, 'ak-venues' => $venues] as $type => $rows) {
            $providers[$type] = new InMemoryDataProvider($type, $rows, identify: $identify, coordinator: $coordinator);
        }
        // The same artists, paged by cursor.
        $providers['ak-paged-artists'] = new InMemoryDataProvider('ak-paged-artists', $artists, identify: $identify, coordinator: $coordinator);
        $factories['ak-paged-artists'] = $factories['ak-artists'];
        $resolver = static fn(string $type, string $id): ?object => isset($providers[$type]) ? $providers[$type]->fetchOne($type, $id) : null;
        foreach ($providers as $type => $provider) {
            JsonApi::provider($provider);
            JsonApi::persister(new InMemoryDataPersister($type, $provider->store(), $factories[$type], $resolver));
        }
    }
}
