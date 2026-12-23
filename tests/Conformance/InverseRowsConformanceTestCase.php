<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\AdminPlaylistResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\AdminTrackResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\AlbumResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\EpisodeResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\InverseCatalog;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\InverseRowsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\ListenerResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\PlaylistResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\TrackResource;
use haddowg\JsonApiLaravel\Tests\Support\InteractsWithOpenApiDocument;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A `BelongsToMany` declared with `inverseOf()` lists the playlists whose link rows point at a
 * track or an episode, over {@see InverseCatalog}. Asserted alike on the in-memory witness and
 * the Eloquent provider.
 */
#[Group('spec:fetching')]
abstract class InverseRowsConformanceTestCase extends Orchestra
{
    use InteractsWithOpenApiDocument;

    protected const string MEDIA_TYPE = 'application/vnd.api+json';

    protected const string PROFILED = 'application/vnd.api+json; profile="https://haddowg.github.io/json-api/profiles/relationship-queries/ https://haddowg.github.io/json-api/profiles/countable/"';

    /**
     * The configuration the next application is built with.
     *
     * @var array<string, mixed>
     */
    private array $beforeRefresh = [];

    /**
     * `eloquent` or `memory`.
     */
    abstract protected function store(): string;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('inverse_rows.store', $this->store());
        $config->set('jsonapi.base_uri', 'http://localhost/api');
        $config->set('jsonapi.atomic_operations.enabled', true);
        $config->set('app.debug', true);
        $config->set('jsonapi.openapi.cache_path', \sys_get_temp_dir() . '/jsonapi-artifacts-' . \uniqid());
        foreach ($this->beforeRefresh as $key => $value) {
            $config->set($key, $value);
        }

        return [JsonApiServiceProvider::class, InverseRowsServiceProvider::class];
    }

    protected function tearDown(): void
    {
        InverseCatalog::reset();
        parent::tearDown();
    }

    #[Test]
    public function theRelatedEndpointListsTheVisibleOwnersOnce(): void
    {
        $data = $this->data('/api/tracks/1/playlists');

        self::assertSame(['1', '3', '5', '6'], \array_column($data, 'id'));
        self::assertSame(['Focus', 'Party', 'Chill', 'Commute'], \array_map(static fn(array $row): mixed => \data_get($row, 'attributes.name'), $data));
        self::assertSame(['1', '6'], \array_column($this->data('/api/tracks/2/playlists'), 'id'));
        self::assertSame([], $this->data('/api/tracks/3/playlists'));
        self::assertSame([], $this->data('/api/tracks/4/playlists'));
    }

    #[Test]
    public function theRelationshipEndpointListsTheSameOwners(): void
    {
        $data = $this->data('/api/tracks/1/relationships/playlists');

        self::assertSame([['playlists', '1'], ['playlists', '3'], ['playlists', '5'], ['playlists', '6']], \array_map(static fn(array $row): array => [$row['type'], $row['id']], $data));
        self::assertSame([], $this->data('/api/tracks/4/relationships/playlists'));
    }

    #[Test]
    public function aUuidKeyMatchesInEitherCase(): void
    {
        self::assertSame(['3', '5'], \array_column($this->data('/api/episodes/' . InverseCatalog::EPISODE . '/playlists'), 'id'));
        self::assertSame([], $this->data('/api/episodes/' . InverseCatalog::OTHER_EPISODE . '/playlists'));
        self::assertSame([['3', '5'], []], $this->linkageOf($this->read('/api/episodes?include=playlists&sort=-title')));
        self::assertSame([InverseCatalog::EPISODE], \array_column($this->data('/api/episodes?filter[inPlaylist]=1'), 'id'));
    }

    #[Test]
    public function anIncludeRendersEachMembersOwnersWithTheirPivot(): void
    {
        $response = $this->read('/api/tracks?include=playlists');

        self::assertSame([['1', '3', '5', '6'], ['1', '6'], [], []], $this->linkageOf($response));
        self::assertEqualsCanonicalizing(['1', '3', '5', '6'], \array_column($this->list($response->json('included')), 'id'));
        self::assertSame(
            ['position' => 3, 'addedAt' => '2026-01-03T08:00:00+00:00', 'note' => 'first', 'caption' => 'Focus holds Alpha at 3'],
            $response->json('data.0.relationships.playlists.data.0.meta.pivot'),
        );
        // Playlist 1 is listed by both tracks, each with its own row's values.
        self::assertSame(['position' => 1, 'addedAt' => '2026-01-01T08:00:00+00:00', 'caption' => 'Focus holds Beta at 1'], $response->json('data.1.relationships.playlists.data.0.meta.pivot'));
    }

    #[Test]
    public function anIncludeReachesTheInverseBelowAnotherRelation(): void
    {
        $response = $this->read('/api/albums?include=tracks.playlists');

        $tracks = \array_values(\array_filter($this->list($response->json('included')), static fn(array $row): bool => $row['type'] === 'tracks'));
        self::assertSame(['1', '2', '3', '4'], \array_column($tracks, 'id'));
        self::assertSame(
            [['1', '3', '5', '6'], ['1', '6'], [], []],
            \array_map(static fn(array $track): array => \array_column((array) \data_get($track, 'relationships.playlists.data'), 'id'), $tracks),
        );
    }

    #[Test]
    public function aLazyInverseRendersLinksOnlyUntilItIsIncluded(): void
    {
        $relationship = $this->read('/api/tracks/1')->json('data.relationships.playlists');

        self::assertIsArray($relationship);
        self::assertArrayHasKey('links', $relationship);
        self::assertArrayNotHasKey('data', $relationship);
    }

    #[Test]
    public function anEagerOrUnlinkedInverseRendersItsDataUnasked(): void
    {
        foreach ([InverseCatalog::playlists()->withData(), InverseCatalog::playlists()->withoutLinks()] as $relation) {
            InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), $relation];
            $this->refreshApplication();
            $this->seedCatalog();

            self::assertSame([['1', '3', '5', '6'], ['1', '6'], [], []], $this->linkageOf($this->read('/api/tracks')));
            self::assertSame(['1', '3', '5', '6'], \array_column($this->list($this->read('/api/tracks/1')->json('data.relationships.playlists.data')), 'id'));
        }
    }

    #[Test]
    public function oneRowRendersTheSamePivotFromBothEnds(): void
    {
        foreach ([1 => ['1', '3', '5', '6'], 2 => ['1', '6']] as $track => $playlists) {
            $related = $this->data('/api/tracks/' . $track . '/playlists');
            $linkage = $this->data('/api/tracks/' . $track . '/relationships/playlists');
            foreach ($playlists as $index => $playlist) {
                // Included, so the forward relation's hooks have the track too.
                $forward = \array_values(\array_filter(
                    $this->list($this->read('/api/playlists/' . $playlist . '?include=items')->json('data.relationships.items.data')),
                    static fn(array $row): bool => $row['type'] === 'tracks' && $row['id'] === (string) $track,
                ))[0]['meta'] ?? null;
                self::assertNotNull($forward);
                self::assertSame($forward, $related[$index]['meta'] ?? null);
                self::assertSame($forward, $linkage[$index]['meta'] ?? null);
            }
        }

        $hidden = \data_get($this->data('/api/tracks/2/playlists'), '0.meta.pivot');
        self::assertIsArray($hidden);
        self::assertArrayNotHasKey('note', $hidden);
        self::assertSame('Focus holds Beta at 1', $hidden['caption'] ?? null);
    }

    #[Test]
    public function pagesAreFullAndCountsAreExact(): void
    {
        InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), InverseCatalog::playlists()->paginate(PagePaginator::make()->withDefaultPerPage(2)->withCount())];
        $this->refreshApplication();
        $this->seedCatalog();

        foreach (['/api/tracks/1/playlists', '/api/tracks/1/relationships/playlists'] as $path) {
            self::assertSame(['1', '3'], \array_column($this->data($path), 'id'));
            self::assertSame(['5', '6'], \array_column($this->data($path . '?page[number]=2'), 'id'));
        }
        self::assertSame(4, $this->read('/api/tracks/1/playlists')->json('meta.total'));

        $response = $this->read('/api/tracks?include=playlists');
        self::assertSame([['1', '3'], ['1', '6'], [], []], $this->linkageOf($response));
        self::assertSame([4, 2, 0, 0], \array_map(static fn(array $row): mixed => \data_get($row, 'relationships.playlists.meta.total'), $this->list($response->json('data'))));
    }

    #[Test]
    public function withCountCountsTheVisibleOwnersOnce(): void
    {
        $totals = fn(string $uri): array => \array_map(static fn(array $row): mixed => \data_get($row, 'relationships.playlists.meta.total'), $this->list($this->read($uri, accept: self::PROFILED)->json('data')));

        self::assertSame([4, 2, 0, 0], $totals('/api/tracks?withCount=playlists'));
        self::assertSame([1, 1, 0, 0], $totals('/api/tracks?withCount=playlists&relatedQuery[playlists][filter][name]=Focus'));
        self::assertSame(4, $this->read('/api/tracks/1/playlists?withCount=_self_', accept: self::PROFILED)->json('meta.total'));
        self::assertSame([2, 0], $totals('/api/episodes?withCount=playlists&sort=-title'));
    }

    #[Test]
    public function aRelatedQueryWindowsEachMembersOwners(): void
    {
        $response = $this->read('/api/tracks?include=playlists&relatedQuery[playlists][sort]=-name', accept: self::PROFILED);
        self::assertSame([['3', '1', '6', '5'], ['1', '6'], [], []], $this->linkageOf($response));

        $response = $this->read('/api/tracks?include=playlists&relatedQuery[playlists][filter][name]=Focus', accept: self::PROFILED);
        self::assertSame([['1'], ['1'], [], []], $this->linkageOf($response));
    }

    #[Test]
    public function theOwnerTypesOwnFiltersAndSortsApply(): void
    {
        self::assertSame(['5', '6', '1', '3'], \array_column($this->data('/api/tracks/1/playlists?sort=name'), 'id'));
        self::assertSame(['3'], \array_column($this->data('/api/tracks/1/relationships/playlists?filter[name]=Party'), 'id'));
        $this->read('/api/tracks/1/playlists?sort=missing', 400);
    }

    #[Test]
    public function theForwardPositionIsNoOrderAndTheInversesOwnDefaultIs(): void
    {
        // Positions 3, 1, 2 and 5 would order the playlists 3, 5, 1, 6.
        self::assertSame(['1', '3', '5', '6'], \array_column($this->data('/api/tracks/1/playlists'), 'id'));

        InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), InverseCatalog::playlists()->defaultSort(new SortDirective(SortByField::make('name'), descending: true))];
        $this->refreshApplication();
        $this->seedCatalog();

        self::assertSame(['3', '1', '6', '5'], \array_column($this->data('/api/tracks/1/playlists'), 'id'));
        self::assertSame([['3', '1', '6', '5'], ['1', '6'], [], []], $this->linkageOf($this->read('/api/tracks?include=playlists')));
    }

    #[Test]
    public function aCursorWalksEveryOwnerOnce(): void
    {
        InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), InverseCatalog::playlists()->paginate(CursorPaginator::make()->withDefaultSize(3))];
        $this->refreshApplication();
        $this->seedCatalog();

        foreach (['?sort=-name' => ['3', '1', '6', '5'], '' => ['1', '3', '5', '6']] as $query => $expected) {
            foreach (['/api/tracks/1/playlists', '/api/tracks/1/relationships/playlists'] as $path) {
                $first = $this->read($path . $query);
                $next = $first->json('links.next.href') ?? $first->json('links.next');
                self::assertIsString($next);
                $second = $this->read($next);
                self::assertSame($expected, [...\array_column($this->list($first->json('data')), 'id'), ...\array_column($this->list($second->json('data')), 'id')]);
                self::assertNull($second->json('links.next'));
                self::assertIsArray($second->json('data.0.meta.pivot'));
            }
        }

        $included = $this->read('/api/tracks?include=playlists');
        self::assertSame([['1', '3', '5'], ['1', '6'], [], []], $this->linkageOf($included));
        self::assertIsString($included->json('data.0.relationships.playlists.links.next.href') ?? $included->json('data.0.relationships.playlists.links.next'));
    }

    #[Test]
    public function filtersCrossTheInverseAnywhereInAPath(): void
    {
        $tracks = fn(string $filter): array => \array_column($this->data('/api/tracks?' . $filter), 'id');
        self::assertSame(['1', '2'], $tracks('filter[inPlaylist]=1'));
        self::assertSame(['3', '4'], $tracks('filter[unlisted]=1'));
        self::assertSame(['1'], $tracks('filter[playlistName]=Party'));
        self::assertSame(['1', '2'], $tracks('filter[playlistName]=Focus'));
        self::assertSame(['1', '2'], $tracks('filter[curatorName]=Bix'));
        self::assertSame(['1', '2'], $tracks('filter[curated]=1'));
        self::assertSame(['1'], $tracks('filter[playlists]=3,5'));
        self::assertSame(['1', '2'], $tracks('filter[playlists]=6'));

        // The rows of a private, deleted or missing playlist match nothing.
        self::assertSame([], $tracks('filter[playlistName]=Private'));
        self::assertSame([], $tracks('filter[playlistName]=Deleted'));
        self::assertSame([], $tracks('filter[playlists]=2,4,99'));

        $albums = fn(string $filter): array => \array_column($this->data('/api/albums?' . $filter), 'id');
        self::assertSame(['1'], $albums('filter[playlistName]=Party'));
        self::assertSame([], $albums('filter[playlistName]=Private'));
        self::assertSame(['1'], $albums('filter[playlisted]=1'));
        self::assertSame(['1'], $albums('filter[curatorName]=Ada'));
    }

    #[Test]
    public function aCollectionActionsFiltersCrossTheInverse(): void
    {
        foreach (['filter[inPlaylist]=1' => ['1', '2'], 'filter[unlisted]=1' => ['3', '4'], 'filter[playlistName]=Party' => ['1'], 'filter[playlistName]=Private' => []] as $query => $ids) {
            $response = $this->write('POST', '/api/tracks/-actions/tally?' . $query, []);
            self::assertSame(200, $response->getStatusCode(), (string) \json_encode($response->json('errors.0.detail')));
            self::assertSame($ids, $response->json('meta.ids'), $query);
        }
    }

    #[Test]
    public function everyWriteOfTheInverseIsRefused(): void
    {
        $linkage = ['data' => [['type' => 'playlists', 'id' => '3']]];
        foreach (['PATCH', 'POST', 'DELETE'] as $method) {
            $this->write($method, '/api/tracks/2/relationships/playlists', $linkage)->assertStatus(403);
        }

        $body = ['data' => ['type' => 'tracks', 'id' => '2', 'attributes' => ['title' => 'Beta'], 'relationships' => ['playlists' => $linkage]]];
        $this->write('PATCH', '/api/tracks/2', $body)->assertOk();
        self::assertSame(['1', '6'], \array_column($this->data('/api/tracks/2/playlists'), 'id'));

        $atomic = $this->call('POST', '/api/operations', [], [], [], [
            'CONTENT_TYPE' => 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"',
            'HTTP_ACCEPT' => 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"',
        ], (string) \json_encode(['atomic:operations' => [['op' => 'add', 'ref' => ['type' => 'tracks', 'id' => '2', 'relationship' => 'playlists'], 'data' => $linkage['data']]]]));
        $atomic->assertStatus(403);
        self::assertSame(['1', '6'], \array_column($this->data('/api/tracks/2/playlists'), 'id'));
    }

    #[Test]
    public function aBodySendingTheInverseIsRefusedWhenTheServerRejectsReadOnlyRelationships(): void
    {
        $this->configure('jsonapi.reject_read_only_relationships', true);
        $body = ['data' => ['type' => 'tracks', 'id' => '2', 'relationships' => ['playlists' => ['data' => []]]]];

        $this->write('PATCH', '/api/tracks/2', $body)->assertStatus(403);
    }

    #[Test]
    public function anInverseWithNoPivotFieldsRendersNoPivot(): void
    {
        InverseCatalog::$rows = InverseCatalog::bareItems();
        $this->refreshApplication();
        $this->seedCatalog();

        $data = $this->data('/api/tracks/1/playlists');
        self::assertSame(['1', '3', '5', '6'], \array_column($data, 'id'));
        self::assertNull(\data_get($data, '0.meta.pivot'));
        self::assertSame([['1', '3', '5', '6'], ['1', '6'], [], []], $this->linkageOf($this->read('/api/tracks?include=playlists')));
    }

    #[Test]
    public function theCatalogIsServable(): void
    {
        self::assertSame([], $this->resolve(ServableResourceWarmer::class)->warm());
    }

    #[Test]
    public function aReadPermissionIsCheckedAgainstTheMember(): void
    {
        InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), InverseCatalog::playlists()->security(read: 'see-lists')];
        $this->refreshApplication();
        $this->seedCatalog();
        Gate::define('see-lists', static fn(?object $user, object $track): bool => ($track->title ?? null) !== 'Beta');

        self::assertSame(['1', '3', '5', '6'], \array_column($this->data('/api/tracks/1/playlists'), 'id'));
        self::assertCount(4, $this->data('/api/tracks/1/relationships/playlists'));
        $this->read('/api/tracks/2/playlists', 403);
        $this->read('/api/tracks/2/relationships/playlists', 403);

        $response = $this->read('/api/tracks?include=playlists');
        self::assertCount(4, (array) $response->json('data.0.relationships.playlists.data'));
        self::assertNull($response->json('data.1.relationships.playlists.data'));
        self::assertNull($this->read('/api/tracks?withCount=playlists', accept: self::PROFILED)->json('data.1.relationships.playlists.meta.total'));
    }

    #[Test]
    public function eachServerReadsItsOwnForwardRelation(): void
    {
        $this->beforeRefresh['jsonapi.servers'] = [
            'default' => ['prefix' => 'api', 'middleware' => [], 'domain' => null],
            'admin' => ['prefix' => 'admin', 'middleware' => [], 'domain' => null],
        ];
        $this->beforeRefresh['inverse_rows.resources'] = [PlaylistResource::class, TrackResource::class, EpisodeResource::class, AlbumResource::class, ListenerResource::class, AdminPlaylistResource::class, AdminTrackResource::class];
        $this->refreshApplication();
        $this->seedCatalog();

        // The admin server counts only the rows stored as `song`, of which playlist 1 has the later.
        $expected = [['1', ['slot' => 9]], ['3', ['slot' => 1]]];
        $identified = fn(string $uri): array => \array_map(static fn(array $row): array => [$row['id'], \data_get($row, 'meta.pivot')], $this->data($uri));
        for ($i = 0; $i < 2; $i++) {
            self::assertSame($expected, $identified('/admin/tracks/1/playlists'));
            self::assertSame($expected, $identified('/admin/tracks/1/relationships/playlists'));
            self::assertSame([['1', '3'], [], [], []], $this->linkageOf($this->read('/admin/tracks?include=playlists')));
            self::assertSame(['1'], \array_column($this->data('/admin/tracks?filter[inPlaylist]=1'), 'id'));

            self::assertSame(['1', '3', '5', '6'], \array_column($this->data('/api/tracks/1/playlists'), 'id'));
            self::assertSame(['1', '2'], \array_column($this->data('/api/tracks?filter[inPlaylist]=1'), 'id'));
            $this->app?->forgetScopedInstances();
        }
        self::assertSame([], $this->resolve(ServableResourceWarmer::class)->warm());
    }

    #[Test]
    public function theDocumentShowsAReadOnlyRelationWithTheInheritedPivot(): void
    {
        $document = $this->get('/docs.json')->json();
        self::assertIsArray($document);

        self::assertSame(['get'], self::methods($document, '/tracks/{id}/playlists'));
        self::assertSame(['get'], self::methods($document, '/tracks/{id}/relationships/playlists'));
        $schemas = \data_get($document, 'components.schemas');
        self::assertIsArray($schemas);
        $pivots = \array_filter($schemas, static fn(int|string $name): bool => \str_contains((string) $name, 'Pivot'), \ARRAY_FILTER_USE_KEY);
        self::assertSame([], \array_filter(\array_keys($pivots), static fn(int|string $name): bool => \str_starts_with((string) $name, 'TracksPlaylists') && \str_contains((string) $name, 'Write')));
        $inherited = $pivots['TracksPlaylistsPivot'] ?? null;
        self::assertIsArray($inherited, \implode(', ', \array_keys($pivots)));
        self::assertSame(['position', 'addedAt', 'note', 'caption'], \array_keys((array) $inherited['properties']));
        self::assertStringNotContainsString('playlists', (string) \json_encode(\data_get($schemas, 'TracksUpdateRequest') ?? \data_get($schemas, 'TracksUpdateResource')));
    }

    /**
     * @param array<array-key, mixed> $document
     *
     * @return list<string>
     */
    private static function methods(array $document, string $path): array
    {
        $paths = $document['paths'] ?? null;
        self::assertIsArray($paths);
        self::assertIsArray($paths[$path] ?? null, \implode(', ', \array_keys($paths)));

        return \array_values(\array_intersect(['get', 'post', 'patch', 'delete'], \array_keys($paths[$path])));
    }

    #[Test]
    public function laterRequestsOnOneWorkerReadTheSameOwners(): void
    {
        self::assertSame(['1', '3', '5', '6'], \array_column($this->data('/api/tracks/1/playlists'), 'id'));
        $this->app?->forgetScopedInstances();
        self::assertSame(['1', '3', '5', '6'], \array_column($this->data('/api/tracks/1/playlists'), 'id'));
        self::assertSame(['1', '2'], \array_column($this->data('/api/tracks?filter[inPlaylist]=1'), 'id'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    protected function seedCatalog(): void {}

    /**
     * Sets `$key` for a freshly built application.
     */
    protected function configure(string $key, mixed $value): void
    {
        $this->beforeRefresh[$key] = $value;
        $this->refreshApplication();
        $this->seedCatalog();
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function read(string $uri, int $status = 200, string $accept = self::MEDIA_TYPE): TestResponse
    {
        $response = $this->get($uri, ['Accept' => $accept]);
        self::assertSame($status, $response->getStatusCode(), (string) \json_encode($response->json('errors.0.detail')));

        return $response;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function write(string $method, string $uri, array $body): TestResponse
    {
        return $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => self::MEDIA_TYPE, 'HTTP_ACCEPT' => self::MEDIA_TYPE], (string) \json_encode($body));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function data(string $uri): array
    {
        return $this->list($this->read($uri)->json('data'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function list(mixed $rows): array
    {
        self::assertIsArray($rows);
        /** @var list<array<string, mixed>> $rows */

        return $rows;
    }

    /**
     * The ids of each primary resource's `playlists` linkage.
     *
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return list<list<mixed>>
     */
    protected function linkageOf(TestResponse $response): array
    {
        return \array_map(function (array $row): array {
            $data = \data_get($row, 'relationships.playlists.data');
            self::assertIsArray($data);

            return \array_column($data, 'id');
        }, $this->list($response->json('data')));
    }
}
