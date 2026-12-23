# Resources

A JSON:API type is a class extending core's `AbstractResource`. It declares the wire `$type`,
the `fields()` inventory (attributes + relations + the id), and optionally `filters()` /
`sorts()`. Discovery finds it; the `#[AsJsonApiResource]` attribute carries the extras. This
page covers the Laravel affordances around a resource; the field/relation/constraint DSL
itself is core's — see core
[fields](https://github.com/haddowg/json-api/blob/main/docs/fields.md),
[relations](https://github.com/haddowg/json-api/blob/main/docs/relations.md), and
[constraints](https://github.com/haddowg/json-api/blob/main/docs/constraints.md).

## Discovery

Any class extending `AbstractResource` under a scanned path (default `app/JsonApi/`) is
discovered — no registration. The scan reads `::$type` statically and constructs the resource
lazily through the container on first use, so a resource may take constructor dependencies.

Escape hatches, called from a service provider's `register()`:

```php
use haddowg\JsonApiLaravel\Facades\JsonApi;

JsonApi::discover([app_path('Api/Resources')]);      // add a scan path
JsonApi::register([\App\Odd\PlaceResource::class]);  // register a class explicitly
```

## `#[AsJsonApiResource]`

The attribute is optional — a bare `AbstractResource` gets all five CRUD operations on the
`default` server. Add it to carry metadata:

```php
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

#[AsJsonApiResource(server: ['default', 'admin'], tags: ['Catalog'])]
final class AlbumResource extends AbstractResource { /* … */ }
```

| Parameter | Purpose |
| --- | --- |
| `type` | declaration-site `$type` override (rare) |
| `server` | server name, list of names, or `null` for the implicit `default` |
| `model` | the Eloquent model backing this type when the name diverges from the convention guess ([eloquent](eloquent.md#the-model-map-three-tiers)) |
| `serializer` / `hydrator` | per-concern override classes ([custom-serializers-hydrators](custom-serializers-hydrators.md)) |
| `operations` | the exposed operation allow-list (`Operation` cases); empty = all five |
| `readOnly` | shorthand for the two fetch operations (mutually exclusive with `operations`) |
| `relatedOnly` | the type serves no endpoint of its own, only as a related, included or action input type ([below](#related-only-types)) |
| `atomic` | `false` keeps the type out of [Atomic Operations](atomic-operations.md#types-a-batch-cant-write) batches as a target while it keeps its own endpoints; a relation written through a foreign key into it still writes it inside a batch |
| `create` / `update` / `delete` / `fetchOne` / `fetchCollection` | per-operation advertised response shape(s) — see [below](#declaring-response-shapes) |
| `policy` | a dedicated API policy class ([authorization](authorization.md)) |
| `abilities` | per-operation Gate ability override ([authorization](authorization.md)) |
| `cacheHeaders` | declarative `Cache-Control`/`Vary` for GET reads (below) |
| `deprecation` / `sunset` / `sunsetLink` | RFC 8594 deprecation headers, and the type's deprecation in the [OpenAPI document](openapi.md#deprecation) (below) |
| `deprecatedOperations` | operations deprecated on their own, by name ([openapi](openapi.md#deprecation)) |
| `tags` | OpenAPI tag names for the type's operations ([openapi](openapi.md)) |

### Restricting operations

```php
use haddowg\JsonApiLaravel\Operation\Operation;

// Read-only, two ways:
#[AsJsonApiResource(readOnly: true)]
#[AsJsonApiResource(operations: [Operation::FetchCollection, Operation::FetchOne])]
```

Only the allowed operations get a route; the rest 404. The `public-profiles` type in the
example is read-only this way.

A resource's `self` link and a create's `Location` header both name the fetch-one route,
`{base}/{uriType}/{id}`, so neither names a URL nothing serves:

- A type that doesn't allow `Operation::FetchOne`, such as one that can only be created or
  only listed, renders no `self` link on its resources. That holds wherever they appear: as
  primary data, in a collection, as a related or included resource, and in an
  [Atomic Operations](atomic-operations.md) result. Its relationship objects keep their
  `self` and `related` links, and a `self` returned from `getLinks()` still renders.
- A create answers `201` with a `Location` header only when the type allows
  `Operation::FetchOne`. A type that
  [opts out of its `self` link](#object-aware-gettype-and-the-self-link-opt-out) and allows
  `FetchOne` keeps the header.

The [OpenAPI document](openapi.md#links-and-describedby) describes such a type without a
`self` link.

### Related-only types

An empty `operations` list means all five, so it can't say "none". Some types need no
endpoints of their own: they're reached only through another type's relationships and
`?include`, or used as a [custom action's `inputType`](actions.md). Declare them
`relatedOnly`:

```php
#[AsJsonApiResource(relatedOnly: true)]
final class ImprintResource extends AbstractResource
{
    public static string $type = 'imprints';
    // ...
}
```

No CRUD route is registered for the type, and none of its own relationship or related
routes, so `/api/imprints/...` doesn't exist. Everything that reaches it through another
type works as before: `GET /api/records/1/imprint`, `?include=imprint`, and an action
taking it as its request document. Its resources render no `self` link and its
relationship objects no links, since those would point at routes that don't exist; a
relationship object with no links carries its linkage `data` instead. In the
[OpenAPI document](openapi.md) the type has no paths and names no tag, its resource object's links
component lists no `self`, and it still gets its create components when an action takes it
as input.

Declaring `relatedOnly: true` with a non-empty `operations` list or with `readOnly: true`
is a constructor `\LogicException`, and mounting a custom action on a related-only type,
including the soft-delete actions `softDeletes` synthesizes, fails discovery. A
related-only type needs no provider or persister.

### Singleton types

Some types have exactly one resource per caller: an inbox, a settings record, a profile.
Declare such a type a singleton and say how to find the caller's resource:

```php
use haddowg\JsonApi\Resource\SingletonContext;
use haddowg\JsonApiLaravel\Operation\SingletonIdResolver;

#[AsJsonApiResource]
final class InboxResource extends AbstractResource
{
    public static string $type = 'inboxes';
    public static string $uriType = 'inbox';
    public static bool $singleton = true;

    public function resolveSingletonId(SingletonContext $context): ?string
    {
        $user = $context->attribute(SingletonIdResolver::USER_ATTRIBUTE);

        return $user === null ? null : (string) Inbox::query()->where('owner_id', $user->id)->value('id');
    }
}
```

The type is served at `/api/inbox` with no `{id}` segment: `GET` fetches the caller's inbox
and `PATCH` updates it. Its relationship and related routes are
`/api/inbox/relationships/{rel}` and `/api/inbox/{rel}`, and its custom actions
`/api/inbox/-actions/{name}`. There is no collection, create, delete or `/api/inbox/{id}`,
so a `POST` or `DELETE` on `/api/inbox` is a `405` and the rest are a `404`. A singleton
serves fetch and update by default, and fetch alone when it is `readOnly`.

The package resolves the caller's id once per request and then runs the ordinary fetch,
update, relationship and action paths with it, so the model's global scopes, the type's
policy, lifecycle hooks, the write transaction and its after-commit callbacks all apply as
they do for any other type. `resolveSingletonId()` gets a `SingletonContext` carrying the
PSR-7 request, the authenticated user, or `null` for a guest, as
`SingletonIdResolver::USER_ATTRIBUTE`, and the Illuminate request as
`SingletonIdResolver::REQUEST_ATTRIBUTE`. A `null` id is a `404`, and so is an id the data
layer doesn't find. `$request->jsonApi()` reports `singleton: true` on the type's routes, and
its target carries no id, since the URL names none.

A `PATCH` body still carries the resource's `id`, as the spec requires of every update, and
the package doesn't fill it in. A client reads the singleton first, or otherwise knows the
caller's id, and sends it in the body. An id other than the caller's is a `409`.

A singleton keeps its real id. Its resources carry it, and other types link to it and include
it as usual: `GET /api/inbox-items?include=inbox` returns the items with their inbox, and
`GET /api/inbox-items/1/inbox` renders it. Only the links into its own endpoints drop the id,
so its `self` link is `/api/inbox` wherever it renders. Like any type, a singleton renders
that `self` only when it [serves its fetch](#restricting-operations): one declared with
`operations: [Operation::Update]` has no `GET /api/inbox`, so its resources carry no `self`
link and the OpenAPI document describes them without one.

Because every one of its links is `/api/inbox`, **a singleton's data layer must expose only
the caller's row.** That is the author's job, usually a global scope on the model or a
[scoping provider](custom-data-providers.md). Without one, a request that reaches another
caller's inbox, through an include or a related endpoint, renders it with a `self` link that
points at the reader's own.

Discovery refuses a singleton that declares a collection fetch, a create or a delete, one
that mounts a collection-scope action, one that is also `relatedOnly`, and a resource that
doesn't override `resolveSingletonId()`. When the same rows also need a collection, declare a
second type over the same model; a model can back several types. A standalone serializer
declares a singleton by implementing `SingletonResourceInterface`, and so can a serializer a
resource names in `serializer:`. A standalone singleton serializer with no `operations` list
serves fetch, and update when it has a hydrator.

### Declaring response shapes

Each operation advertises a default success response — `POST` → `201`, `PATCH` → `200`,
`DELETE` → `204`, `GET` → `200`. Override it per operation with atomic response objects from
`haddowg\JsonApi\OpenApi\Metadata` (a single object or a list). Each names a spec-valid code
for that operation, so an illegal set is rejected at discovery:

```php
use haddowg\JsonApi\OpenApi\Metadata\Accepted;
use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\OpenApi\Metadata\NoContent;

#[AsJsonApiResource(
    // POST /catalog-exports is always asynchronous → 202 only, never 201:
    create: [new Accepted('export-jobs')],
    // DELETE may answer 204 or a 200 meta-only document:
    delete: [new NoContent(), new MetaResult()],
)]
```

| Object | Code | Valid on |
| --- | --- | --- |
| `new Created()` | `201` | create |
| `new Ok()` | `200` | update, fetchOne, fetchCollection |
| `new NoContent()` | `204` | create, update, delete |
| `new Accepted('job-type')` | `202` | create, update |
| `new SeeOther()` | `303` | fetchOne |
| `new MetaResult()` | `200` (meta) | delete |

The param types are the per-operation marker interfaces, so an out-of-place object (e.g. a
`new SeeOther()` under `create`) is a static-analysis error, not just a runtime one. Common
shapes: **sync** (omit — the default); **always-async** `create: [new Accepted('jobs')]`;
**maybe-async** `create: [new Created(), new Accepted('jobs')]`; a client-generated-id create
that echoes nothing `create: [new NoContent()]`; and an async job resource whose fetch
redirects on completion `fetchOne: [new Ok(), new SeeOther()]`. A `202` names the **job type**
whose document is the accepted body. The whole async lifecycle then appears in the generated
[OpenAPI document](openapi.md#per-operation-response-declarations); see [async writes](async.md).

## Sourcing the resource id

The `Id` field chooses the id strategy — every strategy the example exercises:

```php
use haddowg\JsonApi\Resource\Field\Id;

Id::make();                                              // store-provided (auto-increment)
Id::make()->requireClientId()->pattern('^[a-z0-9-]+$'); // client-supplied natural key
Id::make()->uuid()->generated();                        // app-minted UUID v4
Id::make()->ulid()->generated();                        // app-minted ULID
Id::make()->encodeUsing(new ProductIdCodec())->matchAs('prod-[0-9a-f]+'); // opaque encoded id
```

- **Store-provided** (`Id::make()`) — the database assigns the key; `POST` carries no id.
- **Client natural key** (`requireClientId()`) — a `POST` with no id is a `403`
  (ClientGeneratedIdRequired); a value failing `pattern()` is a `422` at `/data/id`. The
  example's `genres` uses a lowercase-slug key.
- **App-minted** (`uuid()->generated()` / `ulid()->generated()`) — the package mints the id
  before persistence. `playlists` uses a UUID, `devices` a ULID.
- **Encoded** (`encodeUsing()`) — a DB integer key never appears on the wire; an
  `IdEncoderInterface` (framework-neutral core interface — the example's `ProductIdCodec`)
  maps it to an opaque token. `matchAs()` pins the route `{id}` regex so a malformed token is
  a route miss. A UUID stored as 16 raw bytes uses the package's `BinaryUuidEncoder`; see
  [UUID keys](eloquent.md#uuid-keys).

`matchAs()` becomes a `->where('id', …)` route constraint — see [routing](routing.md).
When the id lives in a unique column other than the primary key, point the `Id` at it,
`Id::make('identifier')`: see [eloquent § The id is an alternate key](eloquent.md#the-id-is-an-alternate-key).

## Computed and write-only fields

```php
use haddowg\JsonApi\Resource\Field\Integer;

// A read-only value derived at serialize time (no column):
Integer::make('trackCount')->computed()->readOnly()
    ->extractUsing(static fn(mixed $m): int => (int) Accessor::get($m, 'track_count'));

// Accepted and validated on write, never rendered (a credential):
Str::make('password')->writeOnly()->minLength(8)->requiredOnCreate();
```

`readOnlyOnUpdate()` accepts a field on create but freezes it on `PATCH` (the example's
`createdAt`, `favoritedAt`).

The OpenAPI read schema types an attribute as nullable unless a value is guaranteed: every
create must supply it, or its `extractUsing()`/`serializeUsing()` hook declares a non-null
return type (`trackCount` above). A read-only field the server always fills is invisible to
that check, so assert it with `guaranteed()`. The example's playlist `slug`, derived from the
required `title` on every write, is one:

```php
Slug::make('slug')->readOnly()->guaranteed(),
```

## Defaults on create

`default()` declares what a create stores for an attribute the request leaves out. The
example's playlists are private unless the client says otherwise:

```php
Boolean::make('public')->default(false),
```

The value is in the request before validation, so its rules, your `Before*` listeners and the
model all see it, and a date goes through the same storage-zone conversion as a sent one. An
atomic `add` and an action's document input take it too. It is `default` in the create schema
only, and a `PATCH` never applies it. Declaring it here means the model's `$attributes` and
the column needn't agree with the document, since every API create sends a value. Core's
[fields](https://github.com/haddowg/json-api/blob/main/docs/fields.md#default-on-create-default)
covers which fields take one.

## Sparse-by-default fields

For a field that *is* part of the type but is **too expensive to render every time**, mark it
`sparseByDefault()`:

```php
Integer::make('expensiveScore')->storedAs('expensive_score')->sparseByDefault(),
```

It is then omitted from the default response and rendered **only** when the client explicitly
names it in `fields[type]`:

```
GET /sparseWidgets/1                                            → no expensiveScore
GET /sparseWidgets/1?fields[sparseWidgets]=name,expensiveScore  → expensiveScore included
```

Because the field is dropped before its value hook runs, the expensive computation is skipped
on every request that does not ask for it. It stays a fully declared member — a valid
`fields[type]` name, documented in the schema — so, unlike a curated-out field, naming it is
*not* rejected. This is the opt-in inverse of the usual sparse fieldset (present unless
excluded), and is orthogonal to `hidden()` / `writeOnly()` (never rendered even when named).
Applies to relations too.

Witnessed on both providers by
`tests/Conformance/SparseByDefaultConformanceTestCase` (see [core's fields](https://github.com/haddowg/json-api/blob/main/docs/fields.md)).

## Nested fieldsets

A data table showing one column per key of the same object attribute reads a few keys for
every row. An `Obj` or a `Map` declaring `nestedFieldset()` lets the request name those
keys alone, as `<attribute>.<key>` members of `fields[type]`. The workbench `AlbumResource`
does it for `credits`, keyed by role:

```php
Obj::make('credits')->nullable()
    ->additionalProperties(Str::make('*'))
    ->nestedFieldset(pattern: '[a-z][a-z_]*'),
```

```
GET /albums/1?fields[albums]=title,credits.producer,credits.artwork
```

The album renders `title` and a `credits` object holding only `producer` and `artwork`.
`nestedFieldset()` also takes a predicate, `fn (string $key, JsonApiRequestInterface $request): bool`,
alone or with the pattern. An `extractUsing()` or `computedUsing()` hook on the field receives
the selected keys as a fourth `?NestedFieldset $fieldset` argument, `null` when the attribute is taken
whole, so a reader can load only those keys. The value is trimmed to them whatever the hook
returns. The hook's first parameter can be typed on your model, as any read hook's can:

```php
Map::make('layout')->fields(Str::make('region'), Str::make('theme'))
    ->nestedFieldset(pattern: '[a-z]+')
    ->extractUsing(static function (Panel $panel, JsonApiRequestInterface $request, string $name, ?NestedFieldset $fieldset): ?array {
        // read only $fieldset->keys when $fieldset isn't null
    }),
```

Eloquent still loads the model and its `json` column whole; only a hook can read less.

A key whose own object declares `nestedFieldset()` can be narrowed in turn, one key per
level. With an `address` declared as

```php
Obj::make('address')->nullable()
    ->fields(
        Str::make('street'),
        Str::make('postcode'),
        Obj::make('geo')->fields(Decimal::make('lat'), Decimal::make('lng'))->nestedFieldset(pattern: 'lat|lng'),
    )
    ->nestedFieldset(pattern: '[a-z]+'),
```

`fields[people]=address.geo.lat` renders `address` holding only `geo`, and `geo` holding
only `lat`; the street, the postcode and `lng` stay out. Listing a key whole beside a path
into it, `address.geo,address.geo.lat`, renders all of `geo`. An object that declares no
nested fieldset is selected whole, and a longer path below it is an unknown member. The
hook's `NestedFieldset` carries the nested fieldset inside each key: `$fieldset->nested('geo')`
is the one inside `geo`, and `$fieldset->paths()` lists every selected path, such as `postcode` and
`geo.lat`.

A list reaches every item through `*` when its element is an `Obj` declaring
`nestedFieldset()`. The example's `editions` does it for a discography table:

```php
ArrayList::make('editions')->nullable()
    ->of(Obj::make('edition')->fields(
        Str::make('format'),
        Integer::make('year'),
        Str::make('label'),
    )->nestedFieldset(pattern: 'format|year|label')),
```

```
GET /api/albums/1?fields[albums]=title,editions.*.format,editions.*.year
```

renders every edition, in order, each holding only `format` and `year`. The element's
declaration decides the keys after `*`, and a path keeps going through nested objects and
lists, as `<attribute>.*.<key>.<key>`. `editions.*` alone is read as `editions`: it
selects the whole list, narrows nothing and brings no profile. Listing `editions` whole
beside a wildcard path renders every item whole. `*` on a scalar,
an object, a list of scalars or a list whose element declares no nested fieldset is an
unknown member, as is an index such as `editions.0`. A list's hook receives a
`NestedFieldset` holding `*`, whose `items()` is the nested fieldset inside every item.

A `OneOf` takes keys wherever it sits, as an attribute, a child of an object or the items
of a list, once a variant opts in. Each variant declares its keys on its own `Obj`, given to
`variant()` as the one `Obj` named for the variant or returned from `variants()` for a
discriminator bound to an enum. A key is accepted when one variant accepts it, and every
value renders its discriminator and the selected keys its own variant accepts, so
`fields[panels]=hero.src` renders an image hero's `kind` and `src` and only a video hero's
`kind`. A variant that declares no nested fieldset renders only its discriminator under a
nested fieldset.

The rules core defines apply everywhere the type renders: primary data, `included`, related
endpoints, a write answering with the resource, and [atomic](atomic-operations.md) results.
Listing the attribute itself as well renders all of it. A field declared `notSparseField()`
renders whole whatever the fieldset lists, unless the fieldset selects keys of it. A key the
declaration rejects, a dotted member on any other field or a relationship, a path past a key
without a nested fieldset, a `*` anywhere but after a list whose element declares one, an index into a list, and
an empty key are the `400` `FIELDSET_MEMBER_UNRECOGNIZED` an [unknown member](configuration.md#strict_query_parameters)
is. Request bodies are unchanged. A type whose resource names a `serializer:` override is
narrowed the same way, against the resource's fields, as
[custom serializers](custom-serializers-hydrators.md#overriding-a-resources-serializer-or-hydrator-with-a-bound-class)
describes.

`fields[type]` lists field names in JSON:API 1.1, so a response that narrows an attribute
applies core's [Nested Fieldsets profile](https://haddowg.github.io/json-api/profiles/nested-fieldsets/).
A client never sends it. The package registers the profile by default, so a narrowed response's
`Content-Type` carries `profile="https://haddowg.github.io/json-api/profiles/nested-fieldsets/"`
and its `jsonapi.profile` lists the URI, while a request narrowing nothing gets the response it
always did. The generated OpenAPI document lists the profile with the others and gives each
`fields[type]` parameter an `anyOf` of the member enum and one pattern per
nested fieldset path, through an attribute, a nested object or a list, such as `^address\.geo\.(?:lat|lng)$` and
`^editions\.\*\.(?:format|year|label)$`.

Witnessed on both providers by `tests/Conformance/NestedFieldsetsConformanceTestCase` and on the
music catalog by `tests/Feature/MusicCatalog/NestedFieldsetsTestCase`; core's
[field types](https://github.com/haddowg/json-api/blob/main/docs/field-types.md#nested-fieldsets)
cover the declaration.

## Response headers

Declarative HTTP headers on the attribute, layered over `jsonapi.defaults`:

```php
#[AsJsonApiResource(
    cacheHeaders: [
        'max_age' => 3600, 's_maxage' => 86400, 'public' => true, 'vary' => ['Accept'],
        'operations' => ['collection' => ['max_age' => 300]],
    ],
)]
final class GenreResource extends AbstractResource { /* … */ }
```

`cacheHeaders` apply only to a successful `GET`, with an optional per-read-shape
(`collection`/`read`/`related`/`relationship`) override. RFC 8594 deprecation rides **every**
response:

```php
#[AsJsonApiResource(
    deprecation: true,
    sunset: 'Sat, 31 Dec 2050 23:59:59 GMT',
    sunsetLink: 'https://music.example/deprecations/devices',
)]
final class DeviceResource extends AbstractResource { /* … */ }
```

Each server sends the headers of the class it exposes the type through, see
[multi-server](multi-server-and-testing.md#authorization-headers-and-tags-per-server).

`deprecatedOperations` deprecates single operations by name instead of the whole type. A
response to one of them carries `Deprecation: true`, plus the `Sunset` the type declares, and
a response to any other operation of the type carries neither unless the type or a default
declares them:

```php
#[AsJsonApiResource(deprecatedOperations: ['delete', 'fetchRelated.label'])]
final class AlbumResource extends AbstractResource { /* … */ }
```

The same declarations mark the [OpenAPI document](openapi.md#deprecation).

## Object-aware `getType()` and the self-link opt-out

A resource that serves as a **polymorphic member** (of a `MorphTo`/`MorphToMany`) overrides
`getType()` so core resolves the wire type from the object. `jsonapi:optimize` fails when a
candidate doesn't. A relation declared with `identifiedBy()`, `identifiedByColumns()` or
`identifiedByRows()` is exempt, since its stored pair names each target's type:

```php
public function getType(mixed $object): string
{
    return $object instanceof Artist ? 'artists' : '';
}
```

A type can suppress the convention `data.links.self` (the example's `devices`):

```php
public function emitsSelfLink(): bool
{
    return false;
}
```

The [OpenAPI document](openapi.md#links-and-describedby) follows: the type gets a
`<Type>ResourceLinks` component with no `self`, and its example resource objects show none.
A standalone serializer opts out by implementing core's `SelfLinkAwareInterface`.

A type renders a `self` link only when it [allows fetch-one](#restricting-operations), isn't
[related-only](#related-only-types) and hasn't opted out here.

## Declared links

A link that every resource of a type carries, and that clients should find in the
OpenAPI document, is declared in `links()` next to `fields()`. A file uploaded to a signed
URL is the usual case. The URL, the method and headers to send, and when the URL expires
go in the file's `links`, not its attributes:

```php
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Link\DeclaredLink;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

final class FileResource extends AbstractResource
{
    public static string $type = 'files';

    public function fields(): array { /* … */ }

    public function links(): array
    {
        return [
            DeclaredLink::make('upload')
                ->describedAs('Where to PUT the file\'s bytes, until it is uploaded.')
                ->meta(
                    Str::make('method')->in(['PUT'])->guaranteed()
                        ->describedAs('The HTTP method to upload with.')->example('PUT'),
                    ArrayHash::make('headers')->guaranteed()
                        ->describedAs('Headers the upload must send.')->example(['Content-Type' => 'image/png']),
                    DateTime::make('expiresAt')->guaranteed()
                        ->describedAs('When the URL stops working.')->example('2026-10-26T12:00:00+00:00'),
                )
                ->linkUsing(static function (mixed $file, JsonApiRequestInterface $request): ?array {
                    \assert($file instanceof File);
                    if ($file->uploaded_at !== null || Gate::denies('upload', $file)) {
                        return null;
                    }
                    $expiresAt = now()->addMinutes(15);
                    $signed = Storage::disk('s3')->temporaryUploadUrl($file->path, $expiresAt);

                    return [
                        'href' => $signed['url'],
                        'meta' => ['method' => 'PUT', 'headers' => $signed['headers'], 'expiresAt' => $expiresAt],
                    ];
                })
                ->example('https://uploads.example.com/f-1?signature=abc'),
            DeclaredLink::make('download')
                ->hrefUsing(static fn(mixed $file): ?string => $file instanceof File && $file->uploaded_at !== null
                    ? '/files/' . $file->getKey() . '/content'
                    : null)
                ->example('https://api.example.com/files/f-1/content'),
        ];
    }
}
```

`hrefUsing()` builds the href, and `metaUsing()` returns the meta values keyed by member
name. `linkUsing()` does both in one closure, which suits a signing call that returns the
URL and its headers together. A closure that returns `null` leaves the link out of that
resource's `links`, so a gate check or a state check hides it per viewer or per resource.

Each meta member is a field, so it brings its schema, description and example, and its
value renders the way the field renders an attribute. A `DateTime` takes a Carbon instance
and follows the server's [output timezone](configuration.md#output_timezone). `type()`, `title()`, `rel()`,
`hreflang()` and `describedBy()` add static link object members. A link with no meta and
no static members, like `download`, renders as a bare URL string; any other link renders
as a link object on every response.

The example app declares one of each. A track's `preview` is a link object with `format`
and `expiresAt` meta, left out when the track has no duration, and an album's `store` is a
bare URL:

```json
"links": {
  "self": {
    "href": "https://music.example/api/tracks/1",
    "describedby": "/docs.json#/paths/~1tracks~1%7Bid%7D/get"
  },
  "preview": {
    "href": "https://cdn.example.com/previews/1.mp3",
    "type": "audio/mpeg",
    "meta": { "format": "mp3", "expiresAt": "2026-01-01T12:00:00+00:00" }
  }
}
```

Declared links render wherever the resource does: a fetch, a collection, `included`, and
the related endpoint of a pivot relation. When two links share a name, a link
`getLinks()` returns wins, then a declared link, then an action link (`asLink` or an [`ActionLink`](actions.md#showing-an-action-link-only-in-some-states)), then the
convention `self`, which can't be declared. A declared link sharing its name with an
action link fails the OpenAPI export. The [OpenAPI document](openapi.md#links-and-describedby)
lists each declared link by name in `<Type>ResourceLinks`. `links()` runs on the live
resource when the document is built, since the discovery cache can't hold its closures.
Core's [links guide](https://github.com/haddowg/json-api/blob/main/docs/links-and-meta.md#declared-links)
has the full builder reference.

## Default includes and include-path safeguards

Override the includes rendered when the client sends no `?include`, and whitelist the dotted
paths a client may request:

```php
public function getDefaultIncludedRelationships(mixed $object): array
{
    return ['artist'];   // GET /albums/1 rides the artist in `included`
}

public function getAllowedIncludePaths(): array
{
    return ['playlists', 'playlists.owner', 'library']; // playlists.tracks → 400
}
```

When a root type should allow nearly every include, list the few to refuse instead. An
excluded path also refuses everything below it:

```php
public function getExcludedIncludePaths(): array
{
    return ['playlists.tracks']; // playlists.tracks and playlists.tracks.album → 400
}
```

Both are exercised by the example (`albums` default include; `users` include whitelist). See
[relationships](relationships.md#include).

## Two types, one model

Two resource types may back the same Eloquent model — the example's admin-only `users` and
the public, narrower `public-profiles` both map to `User`. The curation is the field
inventory: `public-profiles` declares only `displayName`, so no sparse fieldset or include
can resurface the private columns. Convention cannot guess a shared model (nothing named
`PublicProfile` exists), so each such type declares it —
`#[AsJsonApiResource(model: User::class)]` — or the
[explicit map](eloquent.md#the-model-map-three-tiers) covers both. See
[capability-composition](capability-composition.md#one-model-two-types).
