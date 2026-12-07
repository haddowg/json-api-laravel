<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\Support;

use haddowg\JsonApi\Scope\GrantedScopesProviderInterface;
use haddowg\JsonApi\Scope\OperationScopeResolverInterface;
use haddowg\JsonApi\Scope\ScopeCatalogInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Workbench\App\MusicCatalog\Federation\CatalogOwner;
use Workbench\App\MusicCatalog\Security\AuthenticateBearerToken;
use Workbench\App\MusicCatalog\Security\BearerTokenScopes;
use Workbench\App\MusicCatalog\Security\CatalogScopes;

/**
 * The single source of truth for the music-catalog `jsonapi.*` configuration
 * — the exact Laravel translation of the Symfony example's
 * `config/packages/json_api.yaml`, so the projected OpenAPI document is byte-compatible
 * with the bundle's. Both the byte-compat export and any `testbench serve`
 * wiring apply it, so the demo, the diff and the docs share one config.
 *
 * The `info` block and advertised base URIs are normalized away by the byte-compat diff,
 * but are set here anyway so the served/exported document is correct in its own right;
 * `servers`, `tags`, `security`, `max_include_depth`, `profiles` and `pagination.max_per_page` are
 * compared verbatim and MUST match the bundle cell-for-cell.
 */
final class CatalogConfig
{
    /**
     * The client-page-size cap — the single-source-of-truth value the bundle reads from
     * `SeedManifest::MAX_PER_PAGE` (set below core's default of 100 so the clamp is
     * witnessable, and identical on both sides so the `page[size]`/`page[limit]` parameter
     * schemas match).
     */
    public const int MAX_PER_PAGE = 50;

    /**
     * The most values one partitioned page may ask for, as the bundle example sets it.
     */
    public const int MAX_PARTITIONS = 5;

    /**
     * @var list<class-string<\haddowg\JsonApi\Schema\Profile\ProfileInterface>>
     */
    public const array PROFILES = [
        \haddowg\JsonApi\Pagination\CursorPaginationProfile::class,
        \haddowg\JsonApi\Schema\Profile\CountableProfile::class,
        \haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile::class,
        \haddowg\JsonApi\Schema\Profile\NestedFieldsetsProfile::class,
        \haddowg\JsonApi\Schema\Profile\PartitionedPagesProfile::class,
    ];

    public static function apply(Repository $config): void
    {
        // A configured base is used verbatim, so it carries the `default` server's `api` prefix.
        $config->set('jsonapi.base_uri', 'https://music.example/api');
        $config->set('jsonapi.version', '1.1');
        // Include safeguard B: cap the `?include` nesting depth at 2 (the bundle's example
        // value; core's default is 3) so the include-parameter enums match.
        $config->set('jsonapi.max_include_depth', 2);
        $config->set('jsonapi.pagination.max_per_page', self::MAX_PER_PAGE);
        // A partitioned page (`page[partition]`) may ask for at most this many values. The
        // default is 50; set low here so the refusal is easy to witness.
        $config->set('jsonapi.pagination.max_partitions', self::MAX_PARTITIONS);
        // The four built-in profiles, plus Partitioned Pages, which a server applies to the
        // response of every `page[partition]` read and advertises once registered.
        $config->set('jsonapi.profiles', self::PROFILES);
        $config->set('jsonapi.atomic_operations.enabled', true);
        $config->set('jsonapi.atomic_operations.path', '/operations');
        $config->set('jsonapi.atomic_operations.scopes', ['batch']);
        $config->set('jsonapi.servers', self::servers());
        $config->set('jsonapi.federation', self::federation());
        // Serve the document outside debug, as the bundle example does, so its links (and the
        // document's link examples) carry a describedby into it.
        $config->set('jsonapi.openapi.expose_in_prod', true);
        $config->set('jsonapi.openapi.info', self::info());
        $config->set('jsonapi.openapi.security', self::security());
        $config->set('jsonapi.openapi.tags', self::tags());
    }

    /**
     * The two servers: the implicit `default` (served at `/api`) plus a named `admin`
     * server (the minimal multi-server witness) with its own base, which includes its
     * `admin` prefix as the bundle example's does. The routing prefix/domain never reaches
     * the OpenAPI path keys (core keys paths by `uriType`), only the normalized
     * `servers[].url`, so their exact values do not affect the byte-compat diff. Both run
     * {@see AuthenticateBearerToken}, as the bundle example's firewall covers both, so each
     * operation documents the same `401`.
     *
     * @return array<string, array{prefix: string, middleware: list<string>, domain: string|null, base_uri?: string}>
     */
    public static function servers(): array
    {
        return [
            'default' => ['prefix' => 'api', 'middleware' => [AuthenticateBearerToken::class], 'domain' => null],
            'admin' => ['prefix' => 'admin', 'middleware' => [AuthenticateBearerToken::class], 'domain' => null, 'base_uri' => 'https://admin.music.example/admin'],
        ];
    }

    /**
     * Federation: the admin server renders `favorites`, which the default server owns, as a
     * remote type. Its descriptor was imported from the default server's OpenAPI document with
     * `vendor/bin/json-api remote:import ... --types=favorites --owner=catalog`. The owner
     * `catalog` is served in process by another application instance
     * ({@see CatalogOwner}), so every read goes through its routing, middleware and policies,
     * with the caller's forwarded `Authorization` header. A deployed owner would have a
     * `base_uri`.
     *
     * @return array<string, mixed>
     */
    public static function federation(): array
    {
        return [
            'remote_types' => [
                'admin' => [\dirname(__DIR__, 3) . '/config/remote/admin'],
            ],
            'owners' => [
                'catalog' => ['handler' => CatalogOwner::class],
            ],
            'transport' => null,
            'max_url_length' => 6144,
            'max_partitions' => 50,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function info(): array
    {
        return [
            'title' => 'Music Catalog API',
            'version' => '1.0.0',
            'description' => 'A JSON:API music catalogue — albums, artists, tracks, playlists and libraries.',
            'contact' => ['name' => 'Catalog Team', 'url' => null, 'email' => 'api@music.example'],
            'license' => ['name' => 'MIT', 'identifier' => null, 'url' => null],
        ];
    }

    /**
     * Registers the admin server's remote `favorites` ({@see federation()}) when the admin
     * server is configured and the application names no remote types of its own, since the
     * admin server's `users` relate to them. Both data-layer wirings call it.
     */
    public static function bindFederation(Application $app): void
    {
        $app->booting(static function (Application $app): void {
            /** @var Repository $config */
            $config = $app->make('config');
            $servers = $config->get('jsonapi.servers');
            if (\is_array($servers) && isset($servers['admin']) && $config->get('jsonapi.federation.remote_types', []) === []) {
                $config->set('jsonapi.federation', self::federation());
            }
        });
    }

    /**
     * Binds the catalogue's OAuth scope services: the resolver and scope catalogue
     * ({@see CatalogScopes}) and the grant read off the bearer token
     * ({@see BearerTokenScopes}). Both data-layer wirings call it.
     *
     * The playlist and artwork declarations name scopes, which the document lists under the
     * `oauth2` scheme, so the wiring declares that scheme once every provider has registered
     * even where the rest of {@see apply()} is not in place.
     */
    public static function bindScopes(Application $app): void
    {
        $app->singleton(CatalogScopes::class);
        $app->alias(CatalogScopes::class, OperationScopeResolverInterface::class);
        $app->alias(CatalogScopes::class, ScopeCatalogInterface::class);
        $app->singleton(GrantedScopesProviderInterface::class, BearerTokenScopes::class);

        $app->booting(static function (Application $app): void {
            /** @var Repository $config */
            $config = $app->make('config');
            if ($config->get('jsonapi.openapi.security.schemes.oauth2') === null) {
                $config->set('jsonapi.openapi.security.schemes.oauth2', self::oauth2());
            }
        });
    }

    /**
     * A `bearer` scheme + the document-level default requirement — the operations a
     * policy/ability secures inherit this requirement (a `401`), matching the bundle's
     * security-expression projection — and the `oauth2` scheme each operation's scopes are
     * listed under. Its flow declares no scopes; the scope catalogue supplies them.
     *
     * @return array<string, mixed>
     */
    public static function security(): array
    {
        return [
            'schemes' => [
                'bearer' => [
                    'type' => 'bearer',
                    'bearerFormat' => 'JWT',
                    'description' => 'A Bearer access token (the user identifier in this example).',
                ],
                'oauth2' => self::oauth2(),
            ],
            'default_requirement' => [
                ['name' => 'bearer'],
            ],
            'scope_scheme' => 'oauth2',
        ];
    }

    /**
     * The `oauth2` scheme the operation scopes are listed under. Its flow declares no scopes;
     * the scope catalogue supplies them.
     *
     * @return array<string, mixed>
     */
    private static function oauth2(): array
    {
        return [
            'type' => 'oauth2',
            'description' => 'An OAuth 2.0 access token. Its scopes gate the catalogue and library writes.',
            'flows' => [
                'clientCredentials' => [
                    'tokenUrl' => 'https://music.example/oauth/token',
                ],
            ],
        ];
    }

    /**
     * The authoritative top-level tag definitions (descriptions + emit order); a type
     * referencing an undefined tag falls back to its humanized-default tag.
     *
     * @return list<array<string, mixed>>
     */
    public static function tags(): array
    {
        return [
            ['name' => 'Catalog', 'description' => 'Albums and the album lifecycle actions (reissue, summarize, artwork upload).'],
            ['name' => 'Library', 'description' => "A user's saved playlists."],
        ];
    }
}
