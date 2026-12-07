<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\MusicCatalog;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Support\PinsCatalogClock;
use haddowg\JsonApiLaravel\Tests\Support\ServesCatalogOwner;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\MusicCatalog\Federation\CatalogOwner;
use Workbench\App\MusicCatalog\Models\Favorite;
use Workbench\App\MusicCatalog\Models\User;
use Workbench\App\MusicCatalog\Providers\MusicCatalogEloquentServiceProvider;
use Workbench\App\MusicCatalog\Support\CatalogConfig;
use Workbench\Database\Seeders\McCatalogSeeder;

/**
 * The admin server renders `favorites`, which the default server owns, as a remote type
 * (`workbench/config/remote/admin/favorites.json`). Its owner is served in process by a
 * second application instance, so each read passes through the owner's own routing,
 * middleware, scopes and Eloquent scopes with the caller's forwarded token.
 *
 * The two applications share one database connection. Ada (user 1) has the two seeded
 * favorites, a third, and a fourth, private one, which the owner shows to her alone.
 *
 * @internal
 */
#[CoversNothing]
#[Group('federation')]
final class EloquentFederationTest extends Orchestra
{
    use PinsCatalogClock;
    use ServesCatalogOwner;

    private const string MEDIA_TYPE = 'application/vnd.api+json';

    private const string ADA = 'Bearer ada@music.example';

    private const string MALLORY = 'Bearer mallory@music.example';

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            JsonApiServiceProvider::class,
            MusicCatalogEloquentServiceProvider::class,
        ];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        CatalogConfig::apply($config);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        $this->bindCatalogOwner($app);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(\dirname(__DIR__, 3) . '/workbench/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();
        (new McCatalogSeeder())->run();
        User::query()->create(['id' => 3, 'email' => 'mallory@music.example', 'display_name' => 'Mallory', 'preferences' => []]);
        Favorite::query()->create(['id' => 3, 'user_id' => 1, 'favorited_at' => '2024-03-01 09:00:00', 'favoritable_type' => 'mc_track', 'favoritable_id' => '2']);
        Favorite::query()->create(['id' => 4, 'user_id' => 1, 'favorited_at' => '2024-04-01 09:00:00', 'favoritable_type' => 'mc_track', 'favoritable_id' => '1', 'is_private' => true]);
    }

    #[Test]
    public function a_to_many_include_crosses_the_boundary(): void
    {
        $document = $this->read('/admin/users/1?include=favorites', self::ADA)->assertOk()->json();

        self::assertSame(['1', '2', '3', '4'], self::linkageIds(self::at($document, 'data', 'relationships', 'favorites', 'data')));

        $included = self::included($document);
        self::assertSame(['favorites:1', 'favorites:2', 'favorites:3', 'favorites:4'], \array_keys($included));
        self::assertSame(['favoritedAt' => '2024-02-01T00:00:00+00:00'], self::at($included, 'favorites:1', 'attributes'));
        // The owner's own links, as it rendered them.
        self::assertSame('https://music.example/api/favorites/1', self::at($included, 'favorites:1', 'links', 'self', 'href'));
    }

    #[Test]
    public function a_to_one_include_crosses_the_boundary(): void
    {
        $this->pin('2');

        $document = $this->read('/admin/users/1?include=pinnedFavorite', self::ADA)->assertOk()->json();

        self::assertSame(['type' => 'favorites', 'id' => '2'], self::at($document, 'data', 'relationships', 'pinnedFavorite', 'data'));
        self::assertSame(['favorites:2'], \array_keys(self::included($document)));
    }

    #[Test]
    public function a_path_that_leaves_the_owner_comes_back_to_this_server(): void
    {
        $document = $this->read('/admin/users/1?include=favorites.user', self::ADA)->assertOk()->json();

        $included = self::included($document);
        self::assertArrayHasKey('public-profiles:1', $included);
        self::assertSame(['type' => 'public-profiles', 'id' => '1'], self::at($included, 'favorites:1', 'relationships', 'user', 'data'));
        // The admin server loaded the profile itself, so it carries the admin server's links.
        self::assertSame('https://admin.music.example/admin/public-profiles/1', self::at($included, 'public-profiles:1', 'links', 'self', 'href'));
    }

    #[Test]
    public function the_related_endpoint_reads_the_remote_type_as_primary_data(): void
    {
        $document = $this->read('/admin/users/1/favorites?include=user', self::ADA)->assertOk()->json();

        self::assertSame(['1', '2', '3', '4'], self::linkageIds(self::at($document, 'data')));
        self::assertSame(['public-profiles:1'], \array_keys(self::included($document)));
    }

    #[Test]
    public function the_to_one_related_and_relationship_endpoints_read_the_remote_type(): void
    {
        $this->pin('2');

        $related = $this->read('/admin/users/1/pinnedFavorite', self::ADA)->assertOk()->json();
        $relationship = $this->read('/admin/users/1/relationships/favorites', self::MALLORY)->assertOk()->json();

        self::assertSame('2', self::at($related, 'data', 'id'));
        self::assertSame(['favoritedAt' => '2024-02-02T00:00:00+00:00'], self::at($related, 'data', 'attributes'));
        self::assertSame(['1', '2', '3'], self::linkageIds(self::at($relationship, 'data')));
    }

    #[Test]
    public function a_path_past_the_return_hop_is_loaded_like_a_local_path(): void
    {
        // favorites (remote) -> user (a local public-profiles row) -> favorites (remote again):
        // the profile is loaded through its own provider and its relation is read as a level
        // of its own, through the owner, which hides Ada's private favorite from Mallory.
        $asMallory = $this->read('/admin/users/1/favorites?include=user.favorites', self::MALLORY)->assertOk()->json();
        $asAda = $this->read('/admin/users/1/favorites?include=user.favorites', self::ADA)->assertOk()->json();

        self::assertSame(['1', '2', '3'], self::linkageIds(self::at(self::included($asMallory), 'public-profiles:1', 'relationships', 'favorites', 'data')));
        self::assertSame(['1', '2', '3', '4'], self::linkageIds(self::at(self::included($asAda), 'public-profiles:1', 'relationships', 'favorites', 'data')));
        self::assertSame('https://admin.music.example/admin/public-profiles/1', self::at(self::included($asAda), 'public-profiles:1', 'links', 'self', 'href'));
    }

    #[Test]
    public function a_path_past_the_return_hop_is_validated_before_any_remote_read(): void
    {
        $response = $this->read('/admin/users/1/favorites?include=user.bogus', self::ADA);

        $response->assertStatus(400);
        self::assertSame('INCLUSION_UNRECOGNIZED', $response->json('errors.0.code'));
        self::assertFalse($this->catalogOwnerBooted());
    }

    #[Test]
    public function the_related_endpoint_forwards_the_filter_and_sort_the_descriptor_vouches_for(): void
    {
        Favorite::query()->whereKey(3)->update(['favorited_at' => null]);

        $sorted = $this->read('/admin/users/1/favorites?sort=-favoritedAt', self::ADA)->assertOk()->json();
        $undated = $this->read('/admin/users/1/favorites?filter[dated]=false', self::ADA)->assertOk()->json();

        self::assertSame(['4', '2', '1'], self::ids(self::at($sorted, 'data')));
        self::assertSame(['3'], self::ids(self::at($undated, 'data')));
    }

    #[Test]
    public function a_filter_or_sort_the_descriptor_cannot_vouch_for_is_refused_before_any_remote_read(): void
    {
        $filter = $this->read('/admin/users/1/favorites?filter[bogus]=1', self::ADA);
        $sort = $this->read('/admin/users/1/favorites?sort=bogus', self::ADA);

        $filter->assertStatus(400);
        self::assertSame('FILTERING_UNRECOGNIZED', $filter->json('errors.0.code'));
        $sort->assertStatus(400);
        self::assertSame('SORTING_UNRECOGNIZED', $sort->json('errors.0.code'));
        self::assertFalse($this->catalogOwnerBooted());
    }

    #[Test]
    public function a_row_the_view_gate_hides_past_the_return_hop_leaves_no_trace(): void
    {
        // Ada pins a favorite of a user who hides their profile.
        $hidden = User::query()->create(['email' => 'hidden@music.example', 'display_name' => 'Hidden', 'preferences' => ['hideProfile' => true]]);
        $favorite = Favorite::query()->create(['user_id' => $hidden->id, 'favorited_at' => '2024-05-01 09:00:00', 'favoritable_type' => 'mc_track', 'favoritable_id' => '1']);
        $this->pin((string) $favorite->id);
        $key = 'favorites:' . $favorite->id;

        $included = $this->read('/admin/users/1?include=pinnedFavorite.user', self::ADA)->assertOk()->json();
        $linkage = $this->read('/admin/users/1?include=pinnedFavorite', self::ADA)->assertOk()->json();

        self::assertSame([$key], \array_keys(self::included($included)), 'the hidden profile is not included');
        $user = self::at(self::included($included), $key, 'relationships', 'user');
        self::assertIsArray($user);
        self::assertArrayHasKey('data', $user);
        self::assertNull($user['data'], 'nor does its id show as linkage');
        self::assertNull(self::at(self::included($linkage), $key, 'relationships', 'user', 'data'), 'not even when only linkage renders');
        self::assertSame(['type' => 'public-profiles', 'id' => '1'], self::at(self::included($this->read('/admin/users/1?include=favorites', self::ADA)->json()), 'favorites:1', 'relationships', 'user', 'data'));
    }

    #[Test]
    public function a_cursor_page_links_to_the_next_with_the_owners_cursor(): void
    {
        $first = $this->read('/admin/users/1/favorites?page[size]=2', self::ADA)->assertOk()->json();
        $next = self::at($first, 'links', 'next', 'href');
        self::assertIsString($next);
        \parse_str((string) \parse_url($next, \PHP_URL_QUERY), $query);
        $after = self::at($query, 'page', 'after');
        self::assertIsString($after);

        $second = $this->read('/admin/users/1/favorites?page[after]=' . \rawurlencode($after) . '&page[size]=2', self::ADA)->assertOk()->json();

        self::assertSame(['1', '2'], self::ids(self::at($first, 'data')));
        self::assertSame(['3', '4'], self::ids(self::at($second, 'data')));
        self::assertNull(self::at($second, 'links', 'next'));
        self::assertIsString(self::at($second, 'links', 'prev', 'href'));
    }

    #[Test]
    public function the_owner_hides_rows_the_forwarded_token_may_not_see(): void
    {
        $asMallory = $this->read('/admin/users/1?include=favorites', self::MALLORY)->assertOk()->json();
        $anonymous = $this->read('/admin/users/1?include=favorites')->assertOk()->json();
        $asAda = $this->read('/admin/users/1?include=favorites', self::ADA)->assertOk()->json();

        self::assertSame(['1', '2', '3'], self::linkageIds(self::at($asMallory, 'data', 'relationships', 'favorites', 'data')));
        self::assertSame(['1', '2', '3'], self::linkageIds(self::at($anonymous, 'data', 'relationships', 'favorites', 'data')));
        self::assertSame(['1', '2', '3', '4'], self::linkageIds(self::at($asAda, 'data', 'relationships', 'favorites', 'data')));
    }

    #[Test]
    public function a_boundary_hop_the_token_cannot_read_is_refused_before_any_remote_read(): void
    {
        $response = $this->read('/admin/users/1?include=favorites', self::ADA . '#library:write');

        $response->assertStatus(403);
        self::assertSame('INSUFFICIENT_SCOPE', $response->json('errors.0.code'));
        self::assertSame('favorites', $response->json('errors.0.meta.include'));
        self::assertFalse($this->catalogOwnerBooted(), 'the owner was never asked');

        $this->read('/admin/users/1?include=favorites', self::ADA . '#favorites:read')->assertOk();
    }

    #[Test]
    public function admitted_linkage_shows_only_the_ids_the_owner_admits(): void
    {
        $this->pin('4');

        $asMallory = $this->read('/admin/users/1', self::MALLORY)->assertOk()->json();
        $asAda = $this->read('/admin/users/1', self::ADA)->assertOk()->json();
        $linkageAsMallory = $this->read('/admin/users/1/relationships/pinnedFavorite', self::MALLORY)->assertOk()->json();
        $linkageAsAda = $this->read('/admin/users/1/relationships/pinnedFavorite', self::ADA)->assertOk()->json();

        $pinned = self::at($asMallory, 'data', 'relationships', 'pinnedFavorite');
        self::assertIsArray($pinned);
        self::assertArrayHasKey('data', $pinned);
        self::assertNull($pinned['data']);
        self::assertSame(['type' => 'favorites', 'id' => '4'], self::at($asAda, 'data', 'relationships', 'pinnedFavorite', 'data'));
        self::assertIsArray($linkageAsMallory);
        self::assertArrayHasKey('data', $linkageAsMallory);
        self::assertNull($linkageAsMallory['data']);
        self::assertSame(['type' => 'favorites', 'id' => '4'], self::at($linkageAsAda, 'data'));
        self::assertIsArray($asAda);
        self::assertArrayNotHasKey('included', $asAda, 'linkage alone includes nothing');
    }

    #[Test]
    public function an_owner_that_fails_fails_the_request_with_502(): void
    {
        $owner = $this->app?->make(CatalogOwner::class);
        self::assertInstanceOf(CatalogOwner::class, $owner);
        $owner->down = true;

        $response = $this->read('/admin/users/1?include=favorites', self::ADA);

        $response->assertStatus(502);
        self::assertSame('REMOTE_UNAVAILABLE', $response->json('errors.0.code'));
        self::assertSame(['parameter' => 'include'], $response->json('errors.0.source'));
        self::assertSame(['include' => 'favorites'], $response->json('errors.0.meta'));
    }

    #[Test]
    public function the_owner_receives_the_callers_authorization_header(): void
    {
        $this->read('/admin/users/1?include=favorites', self::ADA . '#favorites:read')->assertOk();

        $owner = $this->catalogOwner;
        self::assertNotNull($owner);
        $forwarded = $owner->make('request')->headers->get('Authorization');
        self::assertSame(self::ADA . '#favorites:read', $forwarded);
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function read(string $uri, ?string $authorization = null): TestResponse
    {
        $headers = ['Accept' => self::MEDIA_TYPE];
        if ($authorization !== null) {
            $headers['Authorization'] = $authorization;
        }

        return $this->get($uri, $headers);
    }

    private function pin(?string $favorite): void
    {
        User::query()->whereKey(1)->update(['pinned_favorite_id' => $favorite]);
    }

    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = \is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function included(mixed $document): array
    {
        $included = [];
        foreach (\is_array($document) && \is_array($document['included'] ?? null) ? $document['included'] : [] as $resource) {
            if (\is_array($resource)) {
                $included[\sprintf('%s:%s', \is_string($resource['type'] ?? null) ? $resource['type'] : '', \is_string($resource['id'] ?? null) ? $resource['id'] : '')] = $resource;
            }
        }
        \ksort($included);

        return $included;
    }

    /**
     * The ids of `$data` in their order.
     *
     * @return list<string>
     */
    private static function ids(mixed $data): array
    {
        $ids = [];
        foreach (\is_array($data) ? $data : [] as $resource) {
            if (\is_array($resource) && \is_string($resource['id'] ?? null)) {
                $ids[] = $resource['id'];
            }
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private static function linkageIds(mixed $data): array
    {
        $ids = self::ids($data);
        \sort($ids);

        return $ids;
    }
}
