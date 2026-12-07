<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\MusicCatalog;

use haddowg\JsonApi\Pagination\CursorPaginationProfile;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\PartitionedPagesProfile;
use haddowg\JsonApiLaravel\Tests\Support\PinsCatalogClock;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\MusicCatalog\Support\CatalogConfig;

/**
 * Partitioned pages on `GET /tracks`, which partitions by `album` (a to-one) and by
 * `playlist` (a many-to-many, so one track can sit in two partitions), run on both provider
 * arms.
 *
 * Each arm lays the bundle example's tracks and playlists over the catalogue: tracks 1, 2 and
 * 3 on album 1 and track 4 on album 2, with track 2 explicit, which the `tracks` default
 * filter hides. The bundle's morning playlist holds tracks 1 and 2, and the evening playlist
 * its suite adds holds tracks 1, 3 and 4, so track 1 is on both.
 *
 * @internal
 */
#[CoversNothing]
abstract class PartitionedPagesTestCase extends Orchestra
{
    use PinsCatalogClock;

    public const string MEDIA_TYPE = 'application/vnd.api+json';

    protected const string MORNING = '00000000-0000-4000-8000-000000000001';

    protected const string EVENING = '00000000-0000-4000-8000-000000000002';

    protected const string MISSING = '00000000-0000-4000-8000-000000000099';

    /**
     * The bundle example's tracks, as the catalogue's track rows.
     *
     * @var list<array{id: int, album_id: int, title: string, track_number: int, length_seconds: int, explicit: bool, genres: list<string>, preview_offset: ?string}>
     */
    protected const array TRACKS = [
        ['id' => 1, 'album_id' => 1, 'title' => 'Airbag', 'track_number' => 1, 'length_seconds' => 284, 'explicit' => false, 'genres' => ['rock', 'alternative'], 'preview_offset' => '00:00:30'],
        ['id' => 2, 'album_id' => 1, 'title' => 'Paranoid Android', 'track_number' => 2, 'length_seconds' => 383, 'explicit' => true, 'genres' => ['rock', 'progressive'], 'preview_offset' => '00:01:00'],
        ['id' => 3, 'album_id' => 1, 'title' => 'Exit Music (For a Film)', 'track_number' => 3, 'length_seconds' => 264, 'explicit' => false, 'genres' => ['rock'], 'preview_offset' => null],
        ['id' => 4, 'album_id' => 2, 'title' => 'Mysterons', 'track_number' => 1, 'length_seconds' => 305, 'explicit' => false, 'genres' => ['trip-hop'], 'preview_offset' => '00:00:45'],
    ];

    /**
     * The tracks on each playlist.
     *
     * @var array<string, list<int>>
     */
    protected const array PLAYLIST_TRACKS = [
        self::MORNING => [1, 2],
        self::EVENING => [1, 3, 4],
    ];

    /**
     * The bundle example's playlists, keyed by id, with their titles and slugs.
     *
     * @var array<string, array{string, string}>
     */
    protected const array PLAYLISTS = [
        self::MORNING => ['Morning Mix', 'morning-mix'],
        self::EVENING => ['Evening Mix', 'evening-mix'],
    ];

    /**
     * Lays {@see TRACKS}, {@see PLAYLISTS} and {@see PLAYLIST_TRACKS} over the arm's
     * catalogue, as the only plain playlist memberships.
     */
    abstract protected function seedPartitions(): void;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPartitions();
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        // The bundle example serves the API at the root of https://music.example.
        $config->set('jsonapi.base_uri', 'https://music.example');
        $config->set('jsonapi.servers', [
            'default' => ['prefix' => '', 'middleware' => [], 'domain' => null],
            'admin' => ['prefix' => 'admin', 'middleware' => [], 'domain' => null],
        ]);
        $config->set('jsonapi.openapi.expose_in_prod', true);
        $config->set('jsonapi.pagination.max_per_page', CatalogConfig::MAX_PER_PAGE);
        $config->set('jsonapi.pagination.max_partitions', CatalogConfig::MAX_PARTITIONS);
        $config->set('jsonapi.profiles', CatalogConfig::PROFILES);
    }

    public function test_each_album_gets_its_own_first_page(): void
    {
        $document = $this->fetch('/tracks?filter[album]=2,1&page[partition]=album&page[size]=1');

        self::assertSame(['4', '1'], $this->ids($document));
        self::assertSame([
            '2' => ['ids' => ['4'], 'page' => ['currentPage' => 1, 'perPage' => 1, 'from' => 1, 'to' => 1]],
            '1' => ['ids' => ['1'], 'page' => ['currentPage' => 1, 'perPage' => 1, 'from' => 1, 'to' => 1]],
        ], $this->partitions($document));
        $links = (array) $document->json('links');
        unset($links['describedby']);
        self::assertSame(['self'], \array_keys($links));
    }

    public function test_an_empty_partition_still_gets_an_entry(): void
    {
        // Album 3 doesn't exist here, and in the bundle's example its scope hides it.
        $document = $this->fetch('/tracks?filter[album]=3,1,99&page[partition]=album');

        self::assertSame(['1', '3'], $this->ids($document));
        $partitions = $this->partitions($document);
        self::assertSame(['3', '1', '99'], \array_map(strval(...), \array_keys($partitions)));
        self::assertSame([], $partitions['3']['ids'] ?? null);
        self::assertSame(['1', '3'], $partitions['1']['ids'] ?? null);
        self::assertSame([], $partitions['99']['ids'] ?? null);
    }

    public function test_the_sort_applies_within_each_partition(): void
    {
        $document = $this->fetch('/tracks?filter[album]=1,2&page[partition]=album&sort=-title');

        self::assertSame(['3', '1'], $this->partitions($document)['1']['ids'] ?? null);
        self::assertSame(['4'], $this->partitions($document)['2']['ids'] ?? null);
        self::assertSame(['3', '1', '4'], $this->ids($document));
    }

    public function test_a_sort_through_a_relation_applies_within_each_partition(): void
    {
        // Dummy sorts before OK Computer, and tracks of one album keep their id order.
        $document = $this->fetch(\sprintf('/tracks?filter[playlist]=%s,%s&page[partition]=playlist&sort=albumTitle', self::EVENING, self::MORNING));

        self::assertSame(['4', '1', '3'], $this->partitions($document)[self::EVENING]['ids'] ?? null);
        self::assertSame(['1'], $this->partitions($document)[self::MORNING]['ids'] ?? null);
    }

    public function test_a_later_page_is_that_page_of_every_partition(): void
    {
        $document = $this->fetch('/tracks?filter[album]=1,2&page[partition]=album&page[number]=2&page[size]=1');

        $partitions = $this->partitions($document);
        self::assertSame(['3'], $partitions['1']['ids'] ?? null);
        self::assertSame(2, $partitions['1']['page']['currentPage'] ?? null);
        self::assertSame([], $partitions['2']['ids'] ?? null);
        self::assertSame(['3'], $this->ids($document));
    }

    public function test_a_later_counted_page_still_counts_every_partition(): void
    {
        $document = $this->fetch('/tracks?filter[album]=1,2&page[partition]=album&page[number]=2&page[size]=1&withCount=_self_', countable: true);

        $partitions = $this->partitions($document);
        self::assertSame(['3'], $partitions['1']['ids'] ?? null);
        self::assertSame(2, $partitions['1']['page']['total'] ?? null);
        self::assertSame([], $partitions['2']['ids'] ?? null);
        self::assertSame(1, $partitions['2']['page']['total'] ?? null);
    }

    public function test_a_track_on_two_playlists_is_in_both_partitions_and_in_data_once(): void
    {
        $document = $this->fetch(\sprintf('/tracks?filter[playlist]=%s,%s&page[partition]=playlist', self::EVENING, self::MORNING));

        $partitions = $this->partitions($document);
        self::assertSame(['1', '3', '4'], $partitions[self::EVENING]['ids'] ?? null);
        // Track 2 is on the morning playlist too, but the explicit default hides it.
        self::assertSame(['1'], $partitions[self::MORNING]['ids'] ?? null);
        self::assertSame(['1', '3', '4'], $this->ids($document));
    }

    public function test_includes_load_over_the_union(): void
    {
        $document = $this->fetch(\sprintf('/tracks?filter[playlist]=%s,%s&page[partition]=playlist&include=album', self::MORNING, self::EVENING));

        $albums = \array_map(static fn(mixed $resource): string => \is_array($resource) && \is_string($resource['id'] ?? null) ? $resource['id'] : '', (array) $document->json('included'));
        \sort($albums);
        self::assertSame(['1', '2'], $albums);
    }

    public function test_a_cursor_strategy_serves_the_first_page_of_each_partition(): void
    {
        $response = $this->get('/tracks?filter[album]=1,2&page[partition]=album&page[kind]=cursor&page[size]=1', ['Accept' => self::MEDIA_TYPE]);

        $response->assertOk();
        self::assertStringContainsString(CursorPaginationProfile::URI, (string) $response->headers->get('Content-Type'));
        $partitions = $this->partitions($response);
        self::assertSame(['ids' => ['1'], 'page' => ['perPage' => 1, 'from' => '1', 'to' => '1', 'hasMore' => true]], $partitions['1'] ?? null);
        self::assertSame(['ids' => ['4'], 'page' => ['perPage' => 1, 'from' => '4', 'to' => '4', 'hasMore' => false]], $partitions['2'] ?? null);
    }

    public function test_a_cursor_page_orders_each_partition_by_its_keyset(): void
    {
        $response = $this->get(\sprintf('/tracks?filter[playlist]=%s,%s&page[partition]=playlist&page[kind]=cursor&page[size]=2&sort=albumTitle', self::EVENING, self::MORNING), ['Accept' => self::MEDIA_TYPE]);

        $response->assertOk();
        $partitions = $this->partitions($response);
        self::assertSame(['ids' => ['4', '1'], 'page' => ['perPage' => 2, 'from' => '4', 'to' => '1', 'hasMore' => true]], $partitions[self::EVENING] ?? null);
        self::assertSame(['ids' => ['1'], 'page' => ['perPage' => 2, 'from' => '1', 'to' => '1', 'hasMore' => false]], $partitions[self::MORNING] ?? null);
    }

    public function test_a_cursor_beside_the_partition_is_refused(): void
    {
        $this->assertRefused('/tracks?filter[album]=1&page[partition]=album&page[kind]=cursor&page[after]=abc', 'PAGE_PARTITION_CURSOR_UNSUPPORTED');
    }

    public function test_more_values_than_the_cap_are_refused(): void
    {
        // The example caps a partitioned page at five values.
        $this->fetch('/tracks?filter[album]=1,2,3,4,5&page[partition]=album');
        $this->assertRefused('/tracks?filter[album]=1,2,3,4,5,6&page[partition]=album', 'PAGE_PARTITION_LIMIT_EXCEEDED');
    }

    public function test_the_partition_needs_its_filter(): void
    {
        $this->assertRefused('/tracks?page[partition]=album', 'PAGE_PARTITION_FILTER_MISSING');
    }

    public function test_an_undeclared_key_is_refused(): void
    {
        $this->assertRefused('/tracks?filter[title]=a&page[partition]=title', 'PAGE_PARTITION_UNRECOGNIZED');
    }

    public function test_related_and_relationship_reads_ignore_the_partition(): void
    {
        foreach ([
            '/albums/1/tracks?filter[album]=1&page[partition]=album',
            '/albums/1/relationships/tracks?filter[album]=1&page[partition]=album',
            \sprintf('/playlists/%s/tracks?filter[playlist]=%s&page[partition]=playlist', self::EVENING, self::EVENING),
        ] as $uri) {
            $response = $this->get($uri, ['Accept' => self::MEDIA_TYPE]);
            self::assertSame(200, $response->getStatusCode(), $uri . ': ' . $response->getContent());
            self::assertArrayNotHasKey('partitions', (array) $response->json('meta'), $uri);
        }
    }

    /**
     * The partitioned responses the bundle's music catalog renders, byte for byte; `composer
     * byte-compat` diffs this copy against the bundle's. Set `UPDATE_PARTITION_DOCUMENTS=1` to
     * rewrite them, and read the diff.
     */
    public function test_every_response_is_its_shared_document(): void
    {
        $countable = self::MEDIA_TYPE . ';profile="' . CountableProfile::URI . '"';
        foreach ([
            // A counted page per playlist: track 1 is on both, and the third playlist doesn't exist.
            'counted' => [\sprintf('/tracks?filter[playlist]=%s,%s,%s&page[partition]=playlist&page[size]=2&withCount=_self_', self::EVENING, self::MORNING, self::MISSING), $countable],
            'cursor' => ['/tracks?filter[album]=1,2,3&page[partition]=album&page[kind]=cursor&page[size]=1', self::MEDIA_TYPE],
        ] as $name => [$uri, $accept]) {
            $response = $this->get($uri, ['Accept' => $accept]);
            self::assertSame(200, $response->getStatusCode(), $uri . ': ' . $response->getContent());

            $file = \dirname(__DIR__, 2) . '/Fixtures/PartitionedPages/documents/' . $name . '.json';
            if (\getenv('UPDATE_PARTITION_DOCUMENTS') === '1') {
                \file_put_contents($file, (string) $response->getContent());
            }

            self::assertFileExists($file);
            self::assertSame(\file_get_contents($file), $response->getContent(), $uri);
        }
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function fetch(string $uri, bool $countable = false): TestResponse
    {
        $response = $this->get($uri, ['Accept' => $countable ? self::MEDIA_TYPE . ';profile="' . CountableProfile::URI . '"' : self::MEDIA_TYPE]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString(PartitionedPagesProfile::URI, (string) $response->headers->get('Content-Type'));

        return $response;
    }

    private function assertRefused(string $uri, string $code): void
    {
        $response = $this->get($uri, ['Accept' => self::MEDIA_TYPE]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($code, $response->json('errors.0.code'));
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $document
     *
     * @return list<string>
     */
    protected function ids(TestResponse $document): array
    {
        return \array_map(static fn(mixed $resource): string => \is_array($resource) && \is_string($resource['id'] ?? null) ? $resource['id'] : '', \array_values((array) $document->json('data')));
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $document
     *
     * @return array<array-key, array{ids?: list<string>, page?: array<string, mixed>}>
     */
    private function partitions(TestResponse $document): array
    {
        $partitions = $document->json('meta.partitions');
        self::assertIsArray($partitions);

        /** @var array<array-key, array{ids?: list<string>, page?: array<string, mixed>}> $partitions */
        return $partitions;
    }
}
