# Installation

This page covers installing `haddowg/json-api-laravel`, publishing its configuration, and
the one thing worth knowing up front: **routes register themselves** from your config — the
opposite of the Symfony bundle, where you import a route type by hand.

## Requirements

| Requirement | Constraint |
| --- | --- |
| PHP | `^8.3` (8.3 / 8.4 / 8.5) |
| Laravel | `^12.10 \|\| ^13.0` (via the `illuminate/*` components) |

> [!WARNING]
> [GHSA-4829-mfp9-g3rr](https://github.com/laravel/framework/security/advisories/GHSA-4829-mfp9-g3rr)
> is an operator injection in the two-argument form of `whereRelation()`, `wherePivot()` and
> `whereNot()`, fixed in Laravel 12.77.0 and 13.46.0. The package never calls those forms, but
> an application's own code may, so upgrade to one of those releases.

The hard runtime dependencies beyond Laravel are the PSR-7 bridge the controller uses:
`nyholm/psr7` and `symfony/psr-http-message-bridge`. Both are direct `require` entries, so
installing the package pulls them in.

## Install

```bash
composer require haddowg/json-api-laravel
```

Composer pulls core (`haddowg/json-api`) transitively. The service provider
(`haddowg\JsonApiLaravel\JsonApiServiceProvider`) is registered automatically through
Laravel package discovery — there is nothing to add to `bootstrap/providers.php`.

## Publish the configuration

The package ships a sensible default `config/jsonapi.php`; publish it to customise servers,
pagination, OpenAPI, and the discovery paths:

```bash
php artisan vendor:publish --tag=jsonapi-config
```

This writes `config/jsonapi.php`. The full tree — `base_uri`, `output_timezone`,
`link_objects`, `reject_read_only_attributes`, `reject_read_only_relationships`,
`version`, `strict_query_parameters`,
`max_include_depth`, `pagination`, `profiles`, `defaults` (response headers), `discovery`,
`eloquent`, `servers`, `atomic_operations`, `scopes`, and `openapi` — is documented on
[configuration](configuration.md).

## Where resources live

By default the package scans `app/JsonApi/` for any class extending core's
`AbstractResource` (and for the other capability classes — serializers, actions, providers,
persisters). Drop a resource there and it is discovered, its routes registered, and its
OpenAPI paths projected — no manual registration.

```
app/
└── JsonApi/
    ├── AlbumResource.php
    └── ArtistResource.php
```

Add more scan paths, or register a class that lives elsewhere, from a service provider's
`register()` (see [routing](routing.md) and [resources](resources.md)):

```php
use haddowg\JsonApiLaravel\Facades\JsonApi;

JsonApi::discover([app_path('Api/Resources')]);   // extra scan paths
JsonApi::register([\App\Elsewhere\ChartSerializer::class]); // an explicit class
```

## Optional dependencies

Almost everything is on by default (the Eloquent layer, validation, authorization). The one
opt-in is the opis JSON-Schema linter:

| Package | Enables |
| --- | --- |
| `opis/json-schema` | the testing kit's `SchemaConformanceTrait`, the `assertJsonApiSpecCompliant()` macro, and the optional structural document linter |

```bash
composer require --dev opis/json-schema
```

## Next

You are installed. Continue with [getting-started](getting-started.md) to build your first
endpoint end to end, or jump to [configuration](configuration.md) for the config tree in
full.
