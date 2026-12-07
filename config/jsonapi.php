<?php

declare(strict_types=1);

use haddowg\JsonApi\Schema\JsonApiObject;

return [
    /*
    |--------------------------------------------------------------------------
    | Base URI
    |--------------------------------------------------------------------------
    |
    | The absolute base URI prepended to generated links. An empty string means
    | links derive from the request: its scheme + host, the app's base path when
    | it is served below the web root, and the route prefix of the server that
    | matched (`https://example.test/api`). A configured value is used verbatim,
    | so it must include the server's prefix itself. Set it when the API is
    | served behind a proxy or on a canonical host distinct from the request
    | origin. A server's own `base_uri` (below) overrides it.
    |
    */
    'base_uri' => env('JSONAPI_BASE_URI', ''),

    /*
    |--------------------------------------------------------------------------
    | Output timezone
    |--------------------------------------------------------------------------
    |
    | The zone every DateTime attribute is converted into before it is
    | formatted, such as 'UTC' for an app that stores local times. Date and Time
    | attributes are left alone, because converting a calendar date can move it
    | to another day. A field's own `outputTimezone()` beats this value. Null or
    | an empty string renders each value in the zone it carries. A server's own
    | `output_timezone` (below) overrides it. An identifier PHP does not
    | recognise fails the boot.
    |
    */
    'output_timezone' => env('JSONAPI_OUTPUT_TIMEZONE'),

    /*
    |--------------------------------------------------------------------------
    | Link objects
    |--------------------------------------------------------------------------
    |
    | Whether the links the server builds (resource, relationship, top-level
    | `self`, pagination and action links) render as JSON:API link objects,
    | `{"href": ...}`, which can carry a `describedby` into the OpenAPI document.
    | False renders them as bare URL strings. A server's own `link_objects`
    | (below) overrides it.
    |
    */
    'link_objects' => true,

    /*
    |--------------------------------------------------------------------------
    | Read-only attributes in write bodies
    |--------------------------------------------------------------------------
    |
    | By default a create or update ignores an attribute the client cannot
    | write, such as a read-only or computed one. True refuses the whole body
    | with a `403` (ATTRIBUTE_WRITE_PROHIBITED) naming each such attribute,
    | before validation runs. A server's own `reject_read_only_attributes`
    | (below) overrides it.
    |
    */
    'reject_read_only_attributes' => false,

    /*
    |--------------------------------------------------------------------------
    | JSON:API version
    |--------------------------------------------------------------------------
    |
    | The version advertised in the top-level `jsonapi.version` member.
    |
    */
    'version' => JsonApiObject::VERSION,

    /*
    |--------------------------------------------------------------------------
    | Strict query parameters
    |--------------------------------------------------------------------------
    |
    | When true, an unrecognized top-level query-parameter family is rejected
    | with a 400 up front, so a client typo surfaces as a clean error rather than
    | being silently dropped. Set false to restore the tolerant (silent-ignore)
    | behaviour.
    |
    */
    'strict_query_parameters' => true,

    /*
    |--------------------------------------------------------------------------
    | Maximum include depth
    |--------------------------------------------------------------------------
    |
    | The default cap on relationship-include depth (hops from the primary
    | resource). A non-positive value means unlimited; a resource may override it.
    |
    */
    'max_include_depth' => 3,

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    |
    | `max_per_page` caps the client-controlled page size for the built-in page
    | paginator (a page-size DoS bound). Set to 0 to disable the built-in default
    | paginator entirely (collections then render unpaginated unless a resource
    | declares its own).
    |
    | `max_partitions` caps the values one partitioned page (`page[partition]`) may
    | ask for. More is a 400 PAGE_PARTITION_LIMIT_EXCEEDED. It must be at least 1.
    |
    */
    'pagination' => [
        'max_per_page' => 100,
        'max_partitions' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Profiles
    |--------------------------------------------------------------------------
    |
    | The JSON:API profiles every server recognizes, as class-strings resolved
    | through the container. A registered profile is advertised (in `jsonapi.profile`
    | and the `Content-Type` `profile` parameter) when a client negotiates it, its
    | opt-in query family is parsed only under that negotiation, and its OpenAPI
    | output (the `jsonapi.profile` enum, the Countable `?withCount` parameter, the
    | Relationship Queries `relatedQuery` parameter, the cursor page marker) is
    | generated only when it is registered.
    |
    | The default is the four built-ins, in this order (the order the generated
    | OpenAPI `jsonapi.profile` enum lists them, which must be kept stable for
    | cross-adapter byte-parity). Trim an entry to stop recognizing and advertising
    | that profile — its OpenAPI parameters disappear with it — or append your own
    | ProfileInterface class to recognize a custom profile.
    |
    */
    'profiles' => [
        \haddowg\JsonApi\Pagination\CursorPaginationProfile::class,
        \haddowg\JsonApi\Schema\Profile\CountableProfile::class,
        \haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile::class,
        \haddowg\JsonApi\Schema\Profile\NestedFieldsetsProfile::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Response header defaults
    |--------------------------------------------------------------------------
    |
    | Global declarative response headers, applied to every JSON:API type on every
    | server. A server's own `defaults` block (below) layers over these, and a resource's
    | `#[AsJsonApiResource(cacheHeaders:…, deprecation:…, sunset:…, sunsetLink:…)]`
    | layers over both, key by key. `cache_headers` declares the HTTP cache directives
    | for safe (GET) reads: `max_age`, `s_maxage`, `public`, `private`, `no_cache`,
    | `must_revalidate` and `vary`. It is applied only to a successful GET, never a write
    | or an error; per-read-shape `operations` overrides belong on the resource
    | attribute. `deprecation`, `sunset` and `sunset_link` declare the IETF Deprecation
    | header and the RFC 8594 Sunset header with its companion Link, emitted on every
    | response for the type. All empty or null by default. An unknown key or a value of
    | the wrong type fails the boot.
    |
    */
    'defaults' => [
        'cache_headers' => [],
        'deprecation' => null,
        'sunset' => null,
        'sunset_link' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Discovery
    |--------------------------------------------------------------------------
    |
    | The filesystem paths scanned for JSON:API capability classes (resources,
    | providers/persisters and other SPI
    | implementations). `JsonApi::discover([...])` appends more paths and
    | `JsonApi::register([...])` registers explicit classes without scanning.
    |
    | The scan also picks up your `DescribedErrorInterface` classes, so your own
    | error codes are documented in the OpenAPI catalogue beside core's — add
    | `app_path('Exceptions')` here to have them found. Nothing outside these
    | paths is scanned, so an error class reaches your published contract only
    | because you pointed discovery at it or named it in `JsonApi::register()`.
    |
    | `cache` is an optional path to a pre-built discovery snapshot; when the file
    | exists it is loaded instead of scanning (route:cache-safe). Null = always
    | scan live.
    |
    */
    'discovery' => [
        'paths' => [
            app_path('JsonApi'),
        ],
        'cache' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Eloquent (the reference data layer)
    |--------------------------------------------------------------------------
    |
    | The package auto-registers the reference Eloquent provider/persister pair
    | for every discovered type it can map to a model, below the documented
    | explicit-wiring priority (`-128`), so hand wiring always shadows it. A type
    | maps to a model by, in order: an explicit JsonApi::provider()/persister()
    | registration; the `#[AsJsonApiResource(model: …)]` declaration; or the
    | convention guess — the kebab/plural type studly-singularized under
    | `model_namespace` (`albums` → `App\Models\Album`), claimed only when that
    | class exists and extends Eloquent's Model. Set `model_namespace` to null to
    | disable the convention tier (declared models still map).
    |
    */
    'eloquent' => [
        'model_namespace' => 'App\\Models',
    ],

    /*
    |--------------------------------------------------------------------------
    | Servers
    |--------------------------------------------------------------------------
    |
    | Each configured server is an independent API surface. `prefix` is the URI
    | path prefix, `middleware` the route middleware group(s), and `domain` an
    | optional host constraint. A single-API application needs only the `default`
    | server. Route names are `jsonapi.{type}.{action}` for the default server and
    | `jsonapi.{server}.{type}.{action}` for a named server.
    |
    | Optional per server: `base_uri` overrides the global `base_uri` (include the
    | prefix in it), `output_timezone` overrides the global `output_timezone` (an
    | empty string turns conversion off for that server), `link_objects`
    | overrides the global `link_objects` (null inherits it),
    | `reject_read_only_attributes` overrides the global one (null inherits it),
    | `openapi_examples` overrides `openapi.examples` (null inherits it), `defaults`
    | takes the same keys as the global response-header `defaults` and replaces only
    | the values it sets for that server's responses, and `route_defaults`
    | sets route defaults on every route of the server, such as a default for a
    | `{tenant}` placeholder in the prefix, which the OpenAPI `servers` entry
    | advertises as the variable's default.
    |
    */
    'servers' => [
        'default' => [
            'prefix' => 'api',
            'middleware' => [],
            'domain' => null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Atomic Operations
    |--------------------------------------------------------------------------
    |
    | The JSON:API Atomic Operations extension endpoint (opt-in).
    | `path` is the batch endpoint path.
    |
    | `scopes` lists the OAuth scopes the endpoint itself needs, such as
    | ['batch']. Null asks your scope resolver, and [] declares none. Each
    | operation in a batch is still checked against its own scopes, before the
    | batch writes anything.
    |
    */
    'atomic_operations' => [
        'enabled' => false,
        'path' => '/operations',
        'scopes' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | OAuth scopes
    |--------------------------------------------------------------------------
    |
    | A request is refused with a 403 INSUFFICIENT_SCOPE when its access token
    | lacks a scope its operation needs. You turn this on by binding services in
    | your container, never here, so `config:cache` keeps working:
    |
    |   GrantedScopesProviderInterface  reads the request's granted scopes, and
    |                                   enforcement runs only when it is bound
    |   OperationScopeResolverInterface says which scopes an operation needs
    |   ScopeMatcherInterface           replaces the exact string match
    |   ScopeCatalogInterface           describes each scope for OpenAPI
    |
    | All four live in haddowg\JsonApi\Scope. The resolved scopes are kept in
    | the discovery snapshot `jsonapi:optimize` writes, or without one in the
    | cache store named by `cache_store` (null is the default store).
    |
    */
    'scopes' => [
        'cache_store' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Federation
    |--------------------------------------------------------------------------
    |
    | Remote types: types another server owns, rendered and included here and
    | read from their owner with the caller's own credentials. See the
    | federation docs page.
    |
    | `remote_types` lists, per server name, the descriptor files written by
    | `vendor/bin/json-api remote:import`, or directories whose *.json files
    | are descriptors.
    |
    | `owners` says, per owner name (a descriptor's `owner`), how its reads are
    | sent: over HTTP to `base_uri` with Laravel's Http client, or in process
    | to `handler`, the class of a PSR-15 request handler the container
    | builds. `timeout` and `connect_timeout` are seconds, and null leaves the
    | Http client's own.
    |
    | `transport` names a RemoteTransportInterface class the container builds
    | to send every read instead of the one built from `owners`.
    |
    | `max_url_length` is the longest URL one read sends, the owner's base URI
    | included; longer id lists are split across reads. `max_partitions` is
    | the most parents one partitioned read asks the owner for.
    |
    */
    'federation' => [
        'remote_types' => [],
        'owners' => [],
        'transport' => null,
        'max_url_length' => 6144,
        'max_partitions' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenAPI
    |--------------------------------------------------------------------------
    |
    | Generation + exposure of the OpenAPI 3.1 document and the standalone JSON
    | Schema documents projected from the discovered resources. The document is
    | byte-compatible with the Symfony bundle's for an identical domain, so a
    | `json-api-ts` codegen consumes either backend unchanged.
    |
    | The HTTP routes (`/docs.json`, `/docs.yaml`, `/schemas.json`, `/docs`) are
    | registered only when `app.debug` is true OR `expose_in_prod` is true; the CLI
    | export commands (`jsonapi:openapi:export`, `jsonapi:jsonschema:export`) are
    | always available.
    |
    | `yaml`: serves the same document as `json`, decorated the same way, as
    | `application/yaml` at `path` (default `/docs.yaml`), plus `/{server}/docs.yaml`
    | per named server in separate mode. `enabled` null (the default) serves it when
    | symfony/yaml is installed; true without symfony/yaml fails the boot. The ReDoc
    | viewer offers it as a download beside the JSON.
    |
    | `multi_server`: `separate` emits one document per server (+ per-server routes);
    | `combined` emits a single document unioning every server (requires
    | non-colliding types across servers).
    |
    | `enum_value_descriptions`: how backed-enum values render — `both`, `extensions`
    | (x-enum-* only), or `description` (prose only).
    |
    | `public_path`: when set, `php artisan optimize` also writes static `.json`/`.yaml`
    | files there for a web server / CDN to serve with zero PHP.
    |
    | `cache_path`: the directory the warmed artifacts are stored in (null =
    | storage/framework/cache/jsonapi-openapi).
    |
    | `describedby`: when true (default), each built link object and each document
    | gets a `describedby` naming the operation in the OpenAPI document that
    | describes it, such as `/docs.json#/paths/~1albums~1%7Bid%7D/get`. It only
    | takes effect when a route serves the document (the package's document route
    | behind the expose gate above, or an app route to its OpenApiController) or
    | `document_url` names a document, so it never points at one nobody serves.
    |
    | `document_url`: the URL `describedby` points into, used as given, for a
    | document published somewhere else (a docs site, or a CDN serving the
    | `public_path` files). `{server}` is replaced by the server name, or by
    | `combined` in combined mode. Null (the default) uses the path of the route
    | serving the document, host-relative and including any prefix it is served under.
    |
    | `cache_control`: the `Cache-Control` header for the served `docs.json`,
    | `docs.yaml` and `schemas.json`, e.g. `public, max-age=60, s-maxage=300`.
    | Each always carries an `ETag` of its own and answers a matching
    | `If-None-Match` with a 304. Null (the default) sends no header of its own,
    | which leaves the response private.
    |
    | `serve_allowed_classes`: classes a document's example, default or extension
    | values may hold and still be served to per-request decorators from the
    | serialized copy `optimize` writes. Without them that document is built on
    | each decorated request instead, and `optimize` logs a warning.
    |
    | `examples`: when true (default), each operation's request body and success
    | responses, and each shared error response, carry a worked example built from
    | the `example()` your fields declare and the examples your error codes declare.
    | An operation missing one of those values gets no example, and
    | `jsonapi:openapi:export` prints a warning naming the field (`--strict` fails
    | on any). A server's own `openapi_examples` (above) overrides it.
    |
    */
    'openapi' => [
        'enabled' => true,
        'expose_in_prod' => false,
        'multi_server' => 'separate',
        'enum_value_descriptions' => 'both',
        'public_path' => null,
        'cache_path' => null,
        'describedby' => true,
        'document_url' => null,
        'cache_control' => null,
        'serve_allowed_classes' => [],
        'examples' => true,

        'json' => [
            'path' => '/docs.json',
        ],

        'yaml' => [
            'enabled' => null,
            'path' => '/docs.yaml',
        ],

        'json_schema' => [
            'enabled' => true,
            'path' => '/schemas.json',
        ],

        'ui' => [
            'enabled' => true,
            'renderer' => 'swagger',
            'path' => '/docs',
            // The directory the viewer's assets load from: the swagger-ui-dist package
            // root, or the redoc package's bundles/ directory holding redoc.standalone.js.
            // Null uses the pinned jsDelivr URL.
            'cdn' => null,
            // The exact ReDoc release the redoc renderer loads. A 3.x version loads the
            // ES module build, a 2.x one (e.g. 2.5.4) the classic global script.
            'redoc_version' => '3.0.1',
            // Let ReDoc 3.x send its usage telemetry. False renders
            // disable-telemetry="true" on the <redoc> tag; ReDoc 2.x sends none.
            'redoc_telemetry' => false,
        ],

        // The document `info` block. A null title falls back to `JSON:API`
        // (`JSON:API (<server>)` for a named server); a null version to `1.0.0`.
        'info' => [
            'title' => null,
            'version' => null,
            'description' => null,
            'contact' => [
                'name' => null,
                'url' => null,
                'email' => null,
            ],
            'license' => [
                'name' => null,
                'identifier' => null,
                'url' => null,
            ],
        ],

        // Advertised OAS Server objects (empty = derive one from the base URI).
        'servers' => [],

        // Document-root tag definitions (referenced-but-undefined tags are synthesized).
        'tags' => [],

        // Named security schemes + the document-level default requirement.
        // `scope_scheme` names the scheme each operation's OAuth scopes are listed
        // under; it should be an oauth2 scheme declared in `schemes`.
        'security' => [
            'schemes' => [],
            'default_requirement' => [],
            'scope_scheme' => 'oauth2',
        ],

        'externalDocs' => null,
    ],
];
