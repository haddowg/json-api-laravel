# OpenAPI & documentation

The package projects an **OpenAPI 3.1** document from your discovered resources — no
hand-written spec. It serves a Swagger UI / ReDoc viewer, exposes the document + JSON Schema
over HTTP, and exports them from the CLI. Crucially, for an identical domain the document is
**byte-identical to the Symfony bundle's**, so a `json-api-ts` client
generator consumes either backend unchanged.

## What is projected

Everything the resources declare becomes the document: paths (one per type × operation),
parameters (filter / sort / page / fields / include), request/response schemas,
`components.schemas` (per-type schemas + reusable enum components), tags, and security.
A relation's related and relationship paths are keyed by its URI field name (see
[routing](routing.md#relation-segments)), and a write-only relation carries `writeOnly: true`
in the create and update bodies. A `belongsToMany` with pivot fields gets a response pivot
schema (`<Type><Rel>Pivot`) and a request one (`<Type><Rel>WritePivot`), and a relation whose
[`identifierMeta()`](relationships.md#identifier-meta) declares its `fields:` gets a closed
`<Type><Rel>IdentifierMeta` schema typing each response linkage identifier's `meta`, which on a
`belongsToMany` lists `pivot` among its own properties. A
backed-enum field (`status->enum(AlbumStatus::class)`) projects a reusable
`#/components/schemas/AlbumStatus` with described cases. Each reference to it carries the
enum's backing type, `string` or `integer`, beside a single-entry `allOf` that holds it. A
nullable field pairs that type and `null` with an `anyOf` of the reference and `null`. Either
way the field reads the same type whether its enum is inline or hoisted. [Custom actions](actions.md) and the
[atomic](atomic-operations.md) endpoint project too.

A [singleton](resources.md#singleton-types) type's paths carry no `{id}` parameter, its
operation ids stay `fetchOne.<type>` and `update.<type>`, and its resource component names its
path in `x-singleton`, so a generator can find it with no collection or create endpoint.

The error codes a server can raise are catalogued as `const` branches of named shapes per
status, so a generated client gets a typed exception per code rather than one opaque error
type. Core's codes are always there; your own join them when discovery finds them, and a code
scoped to some operations is offered on those alone — see
[errors](errors.md#documenting-your-own-error-codes).

## Per-operation response declarations {#per-operation-response-declarations}

By default each operation advertises one success response — `POST` → `201`, `PATCH` → `200`,
`DELETE` → `204`, `GET` → `200`. A resource overrides the set per operation with the
[`create`/`update`/`delete`/`fetchOne`/`fetchCollection` params](resources.md#declaring-response-shapes)
on `#[AsJsonApiResource]`, and a [custom action](actions.md) with its `responds` set. This is
how the **asynchronous-write lifecycle** ([async writes](async.md)) becomes part of the
contract:

- `new Accepted('export-jobs')` → a `202 Accepted` whose body is the `export-jobs` document,
  with `Content-Location` (the poll URL) and `Retry-After` headers.
- `new SeeOther()` on `fetchOne` → a `303 See Other` with a `Location` header (the completed
  job redirecting to the produced resource), no body.
- `new NoContent()` → a `204`; `new MetaResult()` → a `200` meta-only document.

So a codegen client sees, from the document alone, that `POST /catalog-exports` returns `202`
pointing at an `export-jobs` resource, and that `GET /export-jobs/{id}` may `303` to the
finished export. Because the responses ride core's shared projection, they are part of the
[byte-compatible](#byte-compatibility-with-the-symfony-bundle) output.

## Typed document meta {#typed-document-meta}

A resource's `documentMeta()` declares the members of each operation's top-level `meta`,
with the field builders an attribute takes (see
[core's typed document meta](https://github.com/haddowg/json-api/blob/main/docs/links-and-meta.md#typed-document-meta)).
The workbench's albums count the explicit albums on each page:

```php
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\Resource\Field\Integer;

public function documentMeta(OperationType $operation, ?string $relation = null): iterable
{
    return match ($operation) {
        OperationType::FetchCollection => [
            Integer::make('explicitCount')->required()->min(0)
                ->describedAs('How many of the albums on this page are marked explicit.')
                ->example(1)
                ->extractUsing(static fn (array $albums): int => \count(\array_filter(
                    $albums,
                    static fn (Album $album): bool => $album->explicit,
                ))),
        ],
        default => [],
    };
}
```

The document then answers `GET /albums` with an `AlbumsFetchCollectionDocument` and
`GET /artists/{id}/albums` with an `ArtistsAlbumsFetchRelatedDocument`, each narrowing the
shared document's `meta` to a closed object marked `x-document-meta`. A type composed
without a resource declares the same method by implementing
`haddowg\JsonApi\Serializer\DeclaresDocumentMetaInterface` on its
[standalone serializer](capability-composition.md).

An action's handler declares its response documents' members per status by implementing
`haddowg\JsonApi\Resource\DeclaresActionDocumentMetaInterface`, since an
`#[AsJsonApiAction]` argument cannot hold field builders. The `responds` list stays as it
is, and the package builds the handler through the container, without a request, when it
reads the action's metadata. The workbench's reissue action reports the album's previous
release date:

```php
public function documentMeta(int $status): iterable
{
    return match ($status) {
        200 => [DateTime::make('previousReleasedAt')->required()->nullable()->example('1997-05-21T00:00:00+00:00')],
        default => [],
    };
}

public function handle(ActionContext $context): DataResponse
{
    // …
    return $context->data($album)->withMeta(['previousReleasedAt' => $previous?->format(\DATE_ATOM)]);
}
```

A delete's `documentMeta(OperationType::Delete)` members apply when the type declares a
meta-only `200` with `#[AsJsonApiResource(delete: [new MetaResult()])]`. The delete then
answers that document with the members filled, their hooks receiving the model it removed.
An `afterDelete` hook may still answer otherwise, and a resource document a
[soft delete](soft-deletes.md) renders is not checked against them.

At runtime the CRUD handler fills each member whose `extractUsing()` hook supplies it once
the handler and its After hooks have built the response. The hook receives the page of
resources as a list for a collection, the one resource otherwise, and the request, and may
type its first parameter accordingly. A collection a singular filter answers with one
resource hands its hooks that resource, and a to-one related endpoint with nothing related
hands them `null`. A value a hook or the handler sets with `withMeta()` wins, and a member
without a hook is left to them. The same members reach a related endpoint serving the type,
its `FetchCollection` ones for a to-many and its `FetchOne` ones for a to-one, and each
result of an [atomic batch](atomic-operations.md). A polymorphic related endpoint serves no
single type and carries none, and a relationship endpoint serves linkage only. A collection
keeps the `page` and `total` members the package writes there.

With `app.debug` on, the controller checks each declaring response's top-level `meta`, and
the atomic batch checks each result that renders a document. Either throws
`DocumentMetaMismatch`, rendered as a `500`, for a missing required member, an undeclared
member or a value of the wrong JSON type. Production checks nothing. A collection member
named `page` or `total`, a member declared twice, or an action's members declared both on
its response and by its handler fails the boot, and `jsonapi:optimize` reports it too.

## Typed request and resource object meta {#typed-request-and-resource-object-meta}

A resource's `requestDocumentMeta()` declares the top-level `meta` each write may send, and its
`resourceMeta()` the `meta` of its resource objects, read and written (see
[core's typed request meta](https://github.com/haddowg/json-api/blob/main/docs/links-and-meta.md#typed-request-meta)).
The workbench's albums say where a create came from, required inside an atomic batch, render
their release year, and take a note for the editors that nothing stores:

```php
use haddowg\JsonApi\Resource\MetaContext;
use haddowg\JsonApi\Resource\RequestMetaContext;

public function requestDocumentMeta(RequestMetaContext $context): iterable
{
    if (!$context->is(OperationType::Create)) {
        return [];
    }
    $source = Str::make('source')->in(['web', 'import', 'api'])->example('web');

    return [$context->isAtomic() ? $source->required() : $source];
}

public function resourceMeta(MetaContext $context): iterable
{
    return [
        Integer::make('releaseYear')->readOnly()->nullable()->example(1969)
            ->extractUsing(static fn (Album $album): ?int => $album->released_at === null ? null : (int) $album->released_at->format('Y')),
        Str::make('editorNote')->writeOnly()->maxLength(500)->example('Remastered edition'),
    ];
}
```

`POST /albums` then takes an `AlbumsCreateRequestDocument`, the shared create request narrowed
to that `meta` and marked `x-request-meta`, and `AlbumsResource` points its `meta` at
`AlbumsResourceMeta`, marked `x-resource-meta`, with `AlbumsCreateResourceMeta` and
`AlbumsUpdateResourceMeta` typing the requests' `data.meta`. An atomic `add` of an album is an
`AlbumsAtomicAddOperation` of its own, carrying the atomic declaration's `meta`. A type composed
without a resource implements core's `DeclaresRequestDocumentMetaInterface` on its
[standalone hydrator](capability-composition.md) and `DeclaresResourceMetaInterface` on its
serializer.

The CRUD handler validates every write's meta before it hydrates, with the same
`illuminate/validation` rules an attribute gets: a member the declaration does not name is a
`422 VALIDATION_FAILED` at `/meta/<member>` or `/data/meta/<member>`, and so is a value its
constraints, its JSON type or its strict date format refuse, each number first put in its
member's type. A delete may send a meta-only body, which is checked against the type's `Delete`
declaration. Inside an [atomic batch](atomic-operations.md) each operation's `meta` is checked
against what its type declares for an atomic operation, at
`/atomic:operations/<n>/meta/<member>`, and the batch's own `meta` stays free-form. An operation
addressed by `href` takes the declaration of the type and write its `href` resolves to, as one
addressed by `ref` does. A type declaring nothing keeps `meta` open in both directions.

The typed values reach the write: `writtenMeta()` on the create, update, save, delete and
relationship events, `HookContext::writtenMeta()` in a resource's
[lifecycle hooks](lifecycle-hooks.md#hookcontext), and `ActionContext::requestMeta()` and
`writtenMeta()` in an [action](actions.md#declaring-request-meta). A write whose type declares
no request meta for it reads an empty top-level `meta` through these, as an action declaring none
does, and one whose type declares no `resourceMeta()` for it reads an empty `data.meta`. The raw
`meta` and `data.meta` stay on the request. `data.meta` members declaring
`fillUsing()` are applied to the model as it hydrates; the others stay on the written meta.

A relationship write answers a meta-only `200` when its type's `documentMeta()` declares
members for the write's case, `OperationType::UpdateRelationship`, `AddRelationship` or
`RemoveRelationship`, which covers that mutation on every relationship of the type. Its second
parameter, `?string $relation = null`, receives the name of the relation written, so an
override can declare one relationship alone; the other relationships then answer their
linkage. Its hooks receive the parent, and it is documented as
`<Type><Rel><Kind>RelationshipDocument` on that relationship's operation. A create's
or update's `202` job document carries what `documentMeta()` declares for `CreateAccepted` or
`UpdateAccepted`, and an action's `202` what its handler's `documentMeta(202)` declares; the
persister's or the action's own `meta` wins.

Every declared `meta` object, pivot fields and `identifierMeta()` members included, is closed: a
write sending an undeclared `meta.pivot` member is a `422`. One `AdditionalProperties::make()`
entry in a declaration opens it, its `of()` typing the extra members, its `extractUsing()`
returning extra members to render and its `fillUsing()` taking the written ones. On a pivot the
Eloquent persister hands that hook a new instance of the relation's pivot model, and writes the
columns the hook sets onto the join row.

With `app.debug` on, the controller and the atomic batch check every rendered resource object's
`meta`, and every linkage identifier's pivot and identifier meta, against the declarations, and
throw `ResourceMetaMismatch`, rendered as a `500`, for a missing required member, an undeclared
member of a closed object or a value of the wrong JSON type. A declared member always wins
over an `AdditionalProperties` entry's member of the same name; in debug the controller marks
the request with core's `RenderedMeta::checking()`, so rendering refuses that clash, naming the
member, with `ResourceMetaMismatch`, or `DocumentMetaMismatch` for a document's top-level
`meta`. Production checks nothing.

The standalone JSON Schema of each type, `GET /schemas.json` and `jsonapi:jsonschema:export`,
types the same `meta` inline: the resource object's `meta` as `<Type>ResourceMeta`, and each
relation's linkage identifiers' `meta` with its declared identifier meta and pivot fields. A
type or relation declaring none keeps an open object.

`getMeta()` is deprecated, for removal in the next major. A resource returning
`[AdditionalProperties::make()->extractUsing(fn ($model, $request) => /* what getMeta() returned */)]`
from `resourceMeta()` renders the same `meta` and documents the object as open. A resource that
overrides `getMeta()` while declaring `resourceMeta()` fails the boot, and so does a member
declared twice, a second `AdditionalProperties` entry, or request meta on an action taking a
raw body; `jsonapi:optimize` reports each of them too.

## Vendor extensions (`x-`) {#vendor-extensions}

A resource can stamp OpenAPI vendor extensions on its operations, for tooling that reads them
(a gateway, a docs portal, a client generator). Declare them on `#[AsJsonApiResource]`:

```php
#[AsJsonApiResource(
    extensions: ['x-feature' => 'agency'],
    operationExtensions: [
        'Create' => ['x-rate-limit' => ['per' => 'minute', 'limit' => 10]],
        'Delete' => ['x-feature' => 'agency-admin'],
    ],
)]
final class AgencyResource extends AbstractResource { /* ... */ }
```

`extensions` lands on every operation the document emits for the type: the CRUD operations,
the related and relationship endpoints of its relations, and its [custom actions](actions.md).
`operationExtensions` adds members to one operation and is merged over `extensions`, so the
operation's value wins on a shared key. Here `DELETE /agencies/{id}` carries
`x-feature: agency-admin` and every other operation `x-feature: agency`.

An `operationExtensions` key takes one of two forms. An `Operation` case value
(`FetchCollection`, `FetchOne`, `Create`, `Update`, `Delete`) names a CRUD operation. A core
operation name, the same names [`operationExamples`](#operation-examples) and
[`operationScopes`](scopes.md) use, reaches any operation that isn't an action:
`fetchCollection`, `fetchOne`, `create`, `update` and `delete`, or `fetchRelated`,
`fetchRelationship`, `updateRelationship`, `addRelationship` or `removeRelationship` followed
by a dot and the relation name. That lets one related endpoint carry its own set without
tagging the whole type:

```php
#[AsJsonApiResource(
    operationExtensions: [
        'fetchRelated.agencies' => ['x-mcp' => false],
    ],
)]
final class ClientResource extends AbstractResource { /* ... */ }
```

[`@haddowg/json-api-mcp`](https://github.com/haddowg/json-api-ts/blob/main/docs/mcp.md) reads
`x-mcp` when it turns the document into tools. `x-mcp: false` leaves that operation's tool
out, and an object with `name`, `title` or `description` overrides those parts of the tool.
It applies to every operation that becomes a tool: the CRUD operations, custom actions, the
related reads, and the relationship read of a relation with no related endpoint, which becomes
a `<type>_<relation>_linkage` tool keyed `fetchRelationship.<relation>`. The relationship read
of a relation that has a related endpoint never becomes a tool, so `x-mcp` on it is ignored.
Here `GET /clients/{id}/agencies` gets no tool and every other operation of the type keeps
its own.

A to-many's `addRelationship.<relation>` and `removeRelationship.<relation>` become
`<type>_<relation>_add` and `<type>_<relation>_remove` tools when the type's update request
leaves the relation out. For a relation the update writes, they become tools only when the
operation declares an `x-mcp` of `true` or an object, and `x-mcp: false` leaves the tool out
either way. `updateRelationship.<relation>` never becomes a tool:

```php
#[AsJsonApiResource(
    operationExtensions: [
        'addRelationship.tracks' => ['x-mcp' => true],
        'removeRelationship.tracks' => ['x-mcp' => ['description' => 'Take tracks off the playlist.']],
    ],
)]
final class PlaylistResource extends AbstractResource { /* ... */ }
```

The relationship read of a [`queriedBy()`](relationships.md#members-a-closure-queries-with-queriedby)
relation, and its related read when it has one, carry `x-mcp: {"parentLinkage": false}`, which
tells the MCP server the relation's linkage is read from those operations, since a parent's
document never renders it. An `x-mcp` you declare for `fetchRelationship.<relation>` or
`fetchRelated.<relation>` merges with it: an object keeps its members and gains
`parentLinkage: false` unless it sets `parentLinkage` itself, and `x-mcp: false` stays as it is.

The two spellings of a CRUD operation, `Create` and `create`, name the same operation, so a
map may use only one of them for it. Each operation's set is built in layers, a later one
winning on a shared key: `extensions`, then the set for that operation, then an action's own
extensions.

Discovery checks the declaration, so a mistake fails at boot rather than in the document:

- every key must start with `x-` and name something after it;
- `x-oai-` and `x-oas-` are reserved by the OpenAPI Initiative and rejected;
- a value is a scalar, `null`, or an array of them, since it is stored in the
  [discovery cache](optimize.md);
- an `operationExtensions` key must be an `Operation` case value or an operation name, a CRUD
  operation it names must be one the type exposes, and no operation may be named twice.

The attribute can't see the type's relations, so a name for a relation the type doesn't have,
such as `fetchRelated.nope`, passes discovery and fails when the document is built, with an
`\InvalidArgumentException` naming the operations the type does expose.

A resource-less type declared with `#[AsJsonApiSerializer]` takes the same two arguments,
checked the same way. A CRUD operation its `operationExtensions` names must be in its
`operations` list:

```php
#[AsJsonApiSerializer(
    type: 'countries',
    operations: [Operation::FetchCollection, Operation::FetchOne],
    extensions: ['x-feature' => 'reference-data'],
    operationExtensions: ['FetchOne' => ['x-cache' => ['ttl' => 3600]]],
)]
final class CountrySerializer implements SerializerInterface { /* ... */ }
```

A type that declares none projects exactly as before.

A custom action can carry its own set through `#[AsJsonApiAction(extensions: ...)]`. It
merges over the mount type's `extensions` the way `operationExtensions` does for a CRUD
operation, under the same key checks.

## Action safety: `x-safety` {#action-safety-x-safety}

An action that declares `readOnly`, `destructive` or `idempotent` on `#[AsJsonApiAction]`
gets an `x-safety` object on its operation holding exactly the flags it declared:

```json
"x-safety": { "readOnly": true }
```

CRUD operations never carry it, since their HTTP method already says how safe they are.
An action can also carry its own vendor extensions, and an action with more than one method
gets one operation id per method. [Custom actions](actions.md#operation-ids-safety-and-extensions)
covers the ids and the declarations discovery rejects.

## Deprecation {#deprecation}

The declarations that send the `Deprecation` and `Sunset` headers also mark the document.
Like the headers, the markers change nothing else: a deprecated operation, field, filter or
sort keeps working exactly as before.

A type declared `#[AsJsonApiResource(deprecation: true)]`, or deprecated on a date, marks
every operation the document emits for it `deprecated: true`. That covers its CRUD
operations, its related and relationship endpoints and its custom actions. A `sunset` adds a
sentence naming the date to the end of each of those operations' descriptions:

```php
#[AsJsonApiResource(deprecation: true, sunset: 'Sat, 31 Dec 2050 23:59:59 GMT')]
final class DeviceResource extends AbstractResource { /* … */ }
```

```json
"/devices": {
  "get": {
    "description": "…\n\nThis operation may stop responding on or after 2050-12-31, its sunset date.",
    "deprecated": true
  }
}
```

The sunset is read as an HTTP-date, a structured-field date such as `@2556143999`, or an ISO
8601 date. A value that is none of these still goes out in the `Sunset` header verbatim, but
the document names no date for it. A sunset marks nothing deprecated on its own.

Only what the type's class declares reaches the document. A `deprecation` or `sunset` from
`jsonapi.defaults` or a server's own `defaults` block still adds the headers to every
response, but marks nothing.

`deprecatedOperations` marks single operations, named the way
[`operationExamples`](#operation-examples) keys them: `fetchCollection`, `fetchOne`,
`create`, `update`, `delete`, or `fetchRelated`, `fetchRelationship`, `updateRelationship`,
`addRelationship` or `removeRelationship` with a dot and the relation name.
`#[AsJsonApiSerializer]` takes it too.

```php
#[AsJsonApiResource(deprecatedOperations: ['delete', 'fetchRelated.label'])]
final class AlbumResource extends AbstractResource { /* … */ }
```

The boot fails on an entry that isn't an operation name, an operation case value such as
`Delete`, a CRUD operation the type doesn't expose, or a relationship mutation on a type that
doesn't expose `Update`. Core fails the projection for a relation the type doesn't have.

An action is deprecated on its own declaration, `#[AsJsonApiAction(deprecated: true)]`, which
marks each of its methods.

Fields, relations, filters and sorts are deprecated where they are declared, with
`->deprecated()`. A relation gets `deprecated: true` on its property under `relationships`,
and its related and relationship endpoints stay unmarked unless `deprecatedOperations` names
them. Core's docs cover [fields](https://github.com/haddowg/json-api/blob/main/docs/fields.md#deprecation-deprecated),
[filters](https://github.com/haddowg/json-api/blob/main/docs/filters.md) and
[sorts](https://github.com/haddowg/json-api/blob/main/docs/sorts.md#deprecating-a-sort), and
[how the document carries each marker](https://github.com/haddowg/json-api/blob/main/docs/openapi.md#deprecation).

A document that carries any marker declares the deprecation tier in its `x-generator`
contract stamp, so an older generator is warned that it may drop them. A document without
one, including one whose only declaration is a sunset, keeps its usual stamp.

## The singular noun in generated prose {#singular-noun}

The generated summaries and descriptions name one resource with the singular of its type
name and the right article, so `agencies` reads "Fetch an agency" and `export-jobs`
"Fetch an export job". Collections keep the plural ("List agencies"). When the inflection
reads badly for your type, name the singular yourself, with
`#[AsJsonApiResource(singular: 'media item')]` or the resource's
`getSingularName(): ?string` hook. Give the noun without an article; the generator picks
"a" or "an". The method hook wins when both are present, and a blank `singular:` fails the
boot. Discovery stores the attribute's value in the [discovery cache](optimize.md), so a
cached app reads the same noun.

```php
#[AsJsonApiResource(singular: 'media item')]
final class MediaResource extends AbstractResource
{
    public static string $type = 'media';
}
```

`#[AsJsonApiSerializer]` has no `singular:` argument, so a resource-less type always gets
the inflected singular.

## Sort examples and filter defaults {#sort-examples-and-filter-defaults}

Every `sort` parameter carries an `example`. On a type's collection it is the resource's
`defaultSort()`, else the first exact sort ascending. On a relation's related and
relationship endpoints the relation's own `defaultSort()` comes first. To show a different
order, override `sortExample()` on the resource:

```php
public function sortExample(): ?array
{
    return ['-releasedAt', 'title'];
}
```

It applies to the type's collection and to the endpoints of any relation to the type that
declares no order of its own. A type whose only sorts are families gets no example.

A filter's `default()` is the `default` of its `filter[<key>]` schema. On a relation's
related and relationship endpoints, a default the relation drops with
[`withoutFilterDefaults()`](relationships.md#dropping-the-related-types-filter-defaults) is
left off, since those reads never apply it.

Core's [sort example](https://github.com/haddowg/json-api/blob/main/docs/sorts.md#the-sort-example)
and [filter documentation](https://github.com/haddowg/json-api/blob/main/docs/filters.md)
guides cover the rest: described sorts and their `x-sort-descriptions` table, presence
filters, and filter family examples.

A relation takes `describedAs()` too, and
[`describedAsOnWrite()`](relationships.md#describing-a-relation) for a text the document
shows only where the relation is written: in create and update request bodies and after the
generated sentence of its relationship write operations.

## Operation examples {#operation-examples}

Every operation's request body and success responses carry a whole worked `example` on
their `application/vnd.api+json` media type, and so does each shared error response. Core
builds them from the examples you already declare: the `example()` on each field, and the
example detail and source on each error code. Nothing is invented, so an operation that
needs a value with no declared example gets none. Give every field an example and every
operation gets one:

```php
Id::make()->example('1'),
Str::make('title')->example('Abbey Road')->required(),
DateTime::make('releasedAt')->example('1969-09-26T00:00:00+00:00'),
```

Core's [operation examples](https://github.com/haddowg/json-api/blob/main/docs/openapi.md#operation-examples)
guide covers what each example holds.

A collection whose paginator counts on every request, one built with `withCount()` on the
resource or on the relation, shows its total and `last` link in the example, as the handler
renders them. A count-free paginator's example shows neither. A cursor paginator never counts
every request, so a countable cursor collection shows the `meta.total` a `withCount=_self_`
request gets, with no `meta.page.total` or `last`.

### Linkage to a type the server does not register

Linkage examples take the related type's `Id` example. A linkage-only relation to a type
this server does not register has no such example, so its relationship endpoints get none
and `--strict` reports them. Declare the id on the relation with `exampleId()`:

```php
BelongsTo::make('owner', 'users')
    ->withoutRelatedEndpoint()
    ->exampleId('1'),
```

The related type's own `Id` example still wins where the server registers it and it has one.
`exampleId()` changes only the examples.

### Replacing or removing one

`operationExamples` on `#[AsJsonApiResource]` replaces or removes an operation's example,
keyed by operation name: `fetchCollection`, `fetchOne`, `create`, `update`, `delete`, and for
a relation `fetchRelated.<relation>`, `fetchRelationship.<relation>`,
`updateRelationship.<relation>`, `addRelationship.<relation>` or
`removeRelationship.<relation>`:

```php
use haddowg\JsonApi\OpenApi\Metadata\OperationExample;

#[AsJsonApiResource(operationExamples: [
    'delete' => new OperationExample(responses: [200 => ['meta' => ['deleted' => true]]]),
    'fetchRelated.tracks' => false,
    'update' => false,
])]
final class PlaylistResource extends AbstractResource { /* ... */ }
```

An `OperationExample` replaces the parts it names and keeps the rest generated. `request`
takes the request document, or `false` for none. `responses` maps a success status to its
document, or to `false`. A `false` or `null` value removes the operation's example
altogether. The documents land in the OpenAPI document as written, so nothing checks them
against the schema.

An unknown operation name, or a CRUD operation the type doesn't expose, fails the boot. A
relation the type doesn't have fails when the document is built. `#[AsJsonApiSerializer]`
takes the same `operationExamples`, which is how a resource-less type, having no fields to
build from, gets an example:

```php
#[AsJsonApiSerializer(
    type: 'countries',
    operations: [Operation::FetchOne],
    operationExamples: [
        'fetchOne' => new OperationExample(responses: [200 => ['data' => ['type' => 'countries', 'id' => 'gb']]]),
    ],
)]
```

A [custom action](actions.md) takes one `example` on `#[AsJsonApiAction]`: an
`OperationExample`, `false` for none, or `null` (the default) to keep the generated one.

The overrides are read off the attributes when the document is built, not stored in the
[discovery cache](optimize.md), so they may hold any value an attribute argument can.

### Switching them off

`jsonapi.openapi.examples` (default `true`) turns generation off for every server. A server's
own `openapi_examples` overrides it, and `null` inherits:

```php
'openapi' => ['examples' => false],

'servers' => [
    'default' => ['prefix' => 'api'],
    'partner' => ['prefix' => 'partner', 'openapi_examples' => true],
],
```

With generation off, the document carries no generated example, ignores the overrides and
reports nothing missing. A combined document follows the `default` server's setting.

## Schemas nothing references are dropped {#schemas-nothing-references-are-dropped}

The finished document carries only the schema components something references. A type that
serves no collection has no `<Type>Collection`, one nothing links to has no
`<Type>ResourceIdentifier`, and so on. Two kinds of schema stay whether or not anything
references them: `ErrorDocument`, the catalogue of every error the server can return, and the
`<Type>Resource` of each type with an operation of its own.

A type with no operation of its own that nothing renders leaves no component at all. A type
that is only an action's document input is one: its request body stays, and its
`<Type>Resource` goes. Such a type leaves `schemas.json` too, since the JSON Schema bundle
describes the same types the document keeps a `<Type>Resource` for, and `jsonapi:jsonschema:export --type=<type>` for it fails
as an unknown type.

The package drops the unreferenced schemas after a build-time decorator (an `OpenApiFactoryInterface` tagged `JsonApiServiceProvider::OPENAPI_FACTORY_TAG`) has run. So:

- a path or component your build-time decorator adds can reference a generated schema no
  generated operation uses, and that schema stays with everything it references;
- a schema your build-time decorator adds itself stays, referenced or not;
- a [serve decorator](#per-request-customisation) runs on the finished document, so it can't reference a generated schema no
  operation uses. That schema is already gone. Reference it from a build-time decorator.

The test helpers that validate a response against a named schema fail with a message saying
the document has no such schema when you name one that was dropped.

## The HTTP routes

When `jsonapi.openapi.enabled` is true **and** (`app.debug` OR `openapi.expose_in_prod`), the
package serves — API-wide, not under a server prefix:

| Route | Serves |
| --- | --- |
| `GET /docs.json` | the default server's OpenAPI document |
| `GET /{server}/docs.json` | a named server's document (e.g. `/admin/docs.json`) |
| `GET /docs.yaml` | the default server's document as YAML, when symfony/yaml is installed |
| `GET /{server}/docs.yaml` | a named server's document as YAML |
| `GET /schemas.json` | the standalone JSON Schema documents |
| `GET /docs` | the viewer UI (Swagger UI by default; ReDoc optional) |

Configure the paths, the renderer, and the prod gate under `jsonapi.openapi` — see
[configuration](configuration.md#openapi). While the document is served, every link the
package builds points at its operation in it; see
[links and `describedby`](#links-and-describedby).

### The YAML document {#the-yaml-document}

```php
'yaml' => [
    'enabled' => null,     // null: on when symfony/yaml is installed
    'path' => '/docs.yaml',
],
```

The YAML route serves the JSON document re-encoded, so it carries everything the JSON one
does: the same serve decorators, pruning, `Cache-Control` and 304 handling. Its
`Content-Type` is `application/yaml` (RFC 9512). Its ETag is computed the same way as the
JSON one with the format folded in, so a JSON tag never matches the YAML document. In
combined mode `/docs.yaml` serves the combined document and there is no per-server route.

symfony/yaml isn't a Laravel dependency, so install it to get the route:

```bash
composer require symfony/yaml
```

With `enabled` left null the route appears once the package is installed. `false` turns it
off. `true` without symfony/yaml fails the boot with a message telling you to install it.

An app that routes the documents itself routes `OpenApiYamlController` the way it routes
`OpenApiController`, with a `server` default naming the server. It answers 404 while YAML
is off:

```php
use haddowg\JsonApiLaravel\Http\OpenApiYamlController;

Route::get('/api/v5/docs.yaml', OpenApiYamlController::class)
    ->defaults('server', 'v5')
    ->name('api.v5.docs.yaml');
```

`OpenApiDocumentUrls` resolves where a server's document is served, as absolute URLs on a
request's host: the package's named routes first, then a named app route to the format's
controller. Its YAML URL is null when YAML is off or no route serves it, and
`downloadUrls()` returns the list Redoc's `downloadUrls` option takes. Use it when you
render your own viewer page:

```php
use haddowg\JsonApiLaravel\OpenApi\OpenApiDocumentUrls;

$urls = app(OpenApiDocumentUrls::class)->forRequest($request, 'v5');
$urls->json;            // https://api.example.test/api/v5/docs.json
$urls->yaml;            // https://api.example.test/api/v5/docs.yaml, or null
$urls->downloadUrls();  // [['title' => 'JSON', 'url' => ...], ['title' => 'YAML', 'url' => ...]]
```

The CLI export and the static `public_path` files write their own YAML and never run serve
decorators.

### The viewer {#the-viewer}

```php
'ui' => [
    'enabled' => true,
    'renderer' => 'swagger',     // swagger | redoc
    'path' => '/docs',
    'cdn' => null,               // override the pinned CDN origin (self-host / air-gap)
    'redoc_version' => '3.0.1',  // the exact ReDoc release; a 2.x one such as 2.5.4 also works
    'redoc_telemetry' => false,
],
```

ReDoc defaults to 3.0.1. Its standalone bundle is an ES module, so the page loads it
with `<script type="module">` and it starts itself from the `<redoc spec-url>` tag.
ReDoc 3 sends usage telemetry unless told not to, so the page renders
`disable-telemetry="true"` on that tag. Set `redoc_telemetry` to `true` to leave the
attribute off and let ReDoc send it.

`redoc_version` takes an exact release, never a range. A 2.x release such as `2.5.4`
(the `OpenApiUiController::REDOC_VERSION_2` constant) switches the page to the 2.x
loader, a classic `<script>` that defines the `Redoc` global. ReDoc 2 has no telemetry,
so `redoc_telemetry` does nothing there. Any other value fails the boot.

ReDoc's download button offers the document as JSON and, while the
[YAML route](#the-yaml-document) is on, as YAML, through its `downloadUrls` option. The URLs
come from `OpenApiDocumentUrls`, on the host the page was requested from. ReDoc 3 parses the
option from the tag's `download-urls` attribute as JSON. ReDoc 2 reads tag attributes only
as strings, so the 2.x page leaves `spec-url` off the tag and calls
`Redoc.init(specUrl, { downloadUrls }, element)` itself. Swagger UI has no such option and
its page is unchanged.

`ui.cdn` replaces the directory the assets load from. For Swagger UI that's the
`swagger-ui-dist` package root. For ReDoc it's the package's `bundles/` directory, the
one holding `redoc.standalone.js`, for either major: the page loads
`<cdn>/redoc.standalone.js`. Mirror the release `redoc_version` names. A 3.x bundle is a
module script, so the server must send it with a JavaScript `Content-Type`, and from
another origin it also needs an `Access-Control-Allow-Origin` header, since browsers
fetch module scripts with CORS. Swagger UI stays pinned to 5.17.14.

## Links and `describedby` {#links-and-describedby}

The links the server builds (each resource's `self`, relationship `self` and `related`,
the top-level `self`, pagination links and `asLink` action links) render as JSON:API link
objects. When the document is served, each one carries a `describedby` pointing at the
operation in the document that describes its target, and the document gets a top-level
`describedby` naming the operation that produced it:

```jsonc
// GET /api/albums/1
{
  "data": {
    "type": "albums",
    "id": "1",
    "links": {
      "self": {
        "href": "https://music.example/api/albums/1",
        "describedby": "/docs.json#/paths/~1albums~1%7Bid%7D/get"
      },
      "store": "https://store.example.com/albums/1",
      "reissue": {
        "href": "https://music.example/api/albums/1/-actions/reissue",
        "describedby": "/docs.json#/paths/~1albums~1%7Bid%7D~1-actions~1reissue/post"
      }
    },
    "relationships": {
      "artist": {
        "links": {
          "self": {
            "href": "https://music.example/api/albums/1/relationships/artist",
            "describedby": "/docs.json#/paths/~1albums~1%7Bid%7D~1relationships~1artist/get"
          },
          "related": {
            "href": "https://music.example/api/albums/1/artist",
            "describedby": "/docs.json#/paths/~1albums~1%7Bid%7D~1artist/get"
          }
        }
      }
    }
  },
  "links": {
    "self": {
      "href": "https://music.example/api/albums/1",
      "describedby": "/docs.json#/paths/~1albums~1%7Bid%7D/get"
    },
    "describedby": { "href": "/docs.json#/paths/~1albums~1%7Bid%7D/get" }
  }
}
```

The fragment is a JSON Pointer to the path and method in `paths`. An action link names the
action's first declared method. A link whose operation the document doesn't carry gets no
`describedby`, so none points at a fragment that isn't there.

The document URL is the path of the server's document route, host-relative and including
any prefix or base path it is served under: `/docs.json` for the default server and
`/{server}/docs.json` for a named one, or `/docs.json` for every server in combined mode.
When the document lives somewhere else, such as a docs site or a CDN serving the
[`public_path`](#warming-for-production) files, name it with `document_url`. It's used as
given, with `{server}` replaced by the server name (or `combined` in combined mode):

```php
// config/jsonapi.php
'openapi' => [
    'document_url' => 'https://docs.music.example/openapi/{server}.json',
],
```

The package picks the document URL for a server in this order:

1. `document_url`, when it's set.
2. The package's own document route: `jsonapi.openapi.json`, or
   `jsonapi.{server}.openapi.json` for a named server.
3. Any other named `GET` route whose action is `OpenApiController`, for an app that
   calls `JsonApi::ignoreRoutes()` and routes the document itself. The action can be the
   invokable class, `OpenApiController::class . '@__invoke'` or the array form. The route
   serves the server named by its `server` default, the default server when it has none,
   or every server its `{server}` constraint accepts. A route that names the server wins
   over a parametric one. In combined mode any such route serves every server.

```php
// routes/web.php
use haddowg\JsonApiLaravel\Http\OpenApiController;

Route::get('/api/v5/docs.json', OpenApiController::class)
    ->defaults('server', 'v5')
    ->name('api.v5.docs');
```

The URL is generated from the route's name, so an unnamed route isn't found.

The third step reads every route, so it doesn't run per request. `artisan optimize` scans
the routes and writes the result beside the documents. Without it, the first request that
needs it scans once for the process. With `app.debug` on, a stored result is ignored, so
a route you add is picked up without clearing anything.

When `describedby` is on, no `document_url` is set, the expose gate is open, and no route
serves a server's document, `artisan optimize` logs a warning naming the server and
suggesting `document_url` or a document route. Links for that server carry no
`describedby`, and nothing fails, since `describedby` is optional. A closed expose gate
is a deliberate choice, so it gets no warning. Neither does a server with no JSON:API
routes registered, such as an unused `default` server in an app that mounts only named
servers; in combined mode the warning needs at least one server with routes. Any route
`Route::jsonApi()` registers counts, so a server mounted only for its Atomic Operations
endpoint or its custom actions still gets the warning.

Links get no `describedby` when the document isn't served and no `document_url` is set
(the expose gate is closed, or generation is disabled), or when `describedby` is `false`.
They stay link objects either way. To render bare URL strings instead, set
`jsonapi.link_objects` to `false`, or the same key on a
[server](configuration.md#servers). A string can't carry a `describedby`, but the
document's own top-level one still renders.

An [Atomic Operations](atomic-operations.md) result's top-level `describedby` names the
atomic endpoint's `POST` (`/docs.json#/paths/~1operations/post` with the default
`atomic_operations.path`), and the resource objects inside it carry the same links as
anywhere else. Error documents get none.

A `describedby` set on a response with `withDescribedby()`, or one inside its `withLinks()`,
replaces the per-operation one, so set it only when a response should point somewhere else.

The generated document describes these links with one shared component per context,
`ResourceLinks`, `DocumentLinks`, `CollectionLinks`, `RelationshipLinks`,
`RelationshipDocumentLinks` and `RelatedDocumentLinks`, each listing the members that
context can render. The link schemas carry no examples. The operation examples show each
response whole, so that's where a type's own link URLs and their `describedby` appear.

A type whose resources carry named links gets its own `<Type>ResourceLinks`, an `allOf` of
`ResourceLinks` and an object with one property per named link. An `asLink` action is
listed there by its name. So is an action the resource links with an
[`ActionLink`](actions.md#showing-an-action-link-only-in-some-states), described by its
`describedAs()` when it sets one. A [declared link](resources.md#declared-links), such as
the album's `store` above, is listed by its name too, with its description and its `meta`
members, and shows up in the operation examples.

A type whose resources carry no `self` link can't extend `ResourceLinks`, which lists `self`.
That is a type that [opts out of it](resources.md#object-aware-gettype-and-the-self-link-opt-out),
one whose [operations leave out fetch-one](resources.md#restricting-operations), or a
[related-only](resources.md#related-only-types) type. Its `<Type>ResourceLinks` is an object
of its own, holding its named links and no `self`, and it gets one even with no named link:

```json
"DevicesResourceLinks": {
  "type": "object",
  "description": "The `links` of a resource object of type `devices`. Its resource objects carry no `self` link.",
  "additionalProperties": { "$ref": "#/components/schemas/LinkObject" }
}
```

The examples that show one of its resource objects leave `self` out as well. The type keeps
its paths and its relationship links. A document describing a type with paths of its own
and no `self` declares the self-link opt-out tier in its `x-generator` contract stamp. A
type that serves no endpoint, such as a related-only one, doesn't raise the stamp.

A create's `201` documents its `Location` header only for a type that serves fetch-one, as
the [response sends it](resources.md#restricting-operations).

`artisan optimize` writes a small map of each document's operations beside it, which is all
a request reads to resolve a `describedby`. Without it, a request reads the operations from
the stored document, or builds the document once for the process when there is none; with
`app.debug` on, the map is then written for later requests.

## The CLI exporters

The export commands are **always available** (independent of the HTTP expose gate):

```bash
php artisan jsonapi:openapi:export --server=default --output=build/openapi.json
php artisan jsonapi:openapi:export --server=admin --format=yaml
php artisan jsonapi:jsonschema:export --server=default --output=build/schemas
php artisan jsonapi:openapi:export --compact --output=build/openapi.min.json
```

`--server` selects the server (default `default`); `--format` is `json` (default) or `yaml`;
`--output` writes to a file/directory (omit for stdout). `jsonapi:jsonschema:export` also
takes `--type` to export one type, written to stdout or to the `--output` file. The document renders byte-clean
(`toJsonString(true)."\n"`).

Both commands pretty-print JSON by default. `--compact` writes each document on a single line
with the same encoding otherwise: slashes and unicode stay unescaped, empty objects stay `{}`,
and the trailing newline is there exactly when the pretty form has one. It works with stdout
and `--output`. YAML has no compact form, so `jsonapi:openapi:export` rejects `--compact` with
`--format=yaml` and exits with status `2`.

`jsonapi:openapi:export` prints a warning on stderr for each value an
[operation example](#operation-examples) needed and found no example for, naming the
operation, the type and the field:

```text
Warning: fetchOne.albums has no example: "albums" declares no example for "releaseInfo".
```

stdout carries only the document, so piping it still works. `--strict` makes any such
warning fail the export with exit code `1` and no document written, for a CI step that keeps
every operation exampled:

```bash
php artisan jsonapi:openapi:export --strict --output=build/openapi.json
```

The export also warns about each [OAuth scope](scopes.md#the-openapi-document) an operation
needs that neither the scope catalogue nor the scope scheme declares, and `--strict` fails on
those too. A scope scheme that is not `oauth2` is a warning only.

## Profile-gated parameters (`x-profile`)

Some query parameters are recognised by the runtime **only when a JSON:API
[profile](https://jsonapi.org/format/#profiles) is negotiated** on the request (its URI
supplied via the `profile` media-type parameter of `Accept` / `Content-Type`). `withCount`
is the built-in case — the count tokens are honoured only under the Countable profile.

The projected document advertises this constraint honestly: every such parameter carries an
**`x-profile`** vendor extension whose value is the profile URI that must be negotiated for
the parameter to take effect. A client (or a codegen tool) that does not negotiate that
profile should treat the parameter as inert. The `withCount` parameter on a countable
collection (`HasMany::make('albums')->countable()`) is emitted as:

```json
{
  "name": "withCount",
  "in": "query",
  "schema": { "type": "array", "items": { "type": "string", "enum": ["tracks"] } },
  "style": "form",
  "explode": false,
  "x-profile": "https://haddowg.github.io/json-api/profiles/countable/"
}
```

The extension is produced by **core's projection**, so it is present on every served build
path — the [warmed artifact](#warming-for-production), the document/viewer controllers, and
the [CLI export](#the-cli-exporters) alike; the package serves the projected document
verbatim. Because it rides the shared projection, it is part of the
[byte-compatible](#byte-compatibility-with-the-symfony-bundle) output — you can grep any
exported document (e.g. `build/laravel-default.json`) for `x-profile` to see it.

## The `info`, `tags`, and `security` blocks {#security}

Fill the document metadata under `jsonapi.openapi`:

```php
'openapi' => [
    'info' => [
        'title' => 'Music Catalog API', 'version' => '1.0.0',
        'description' => 'A JSON:API music catalogue.',
        'contact' => ['name' => 'Catalog Team', 'email' => 'api@music.example'],
        'license' => ['name' => 'MIT'],
    ],
    'tags' => [
        ['name' => 'Catalog', 'description' => 'Albums and album actions.'],
        ['name' => 'Library', 'description' => "A user's saved playlists."],
    ],
    'security' => [
        'schemes' => ['bearer' => ['type' => 'bearer', 'bearerFormat' => 'JWT']],
        'default_requirement' => [['name' => 'bearer']],
    ],
],
```

A resource groups its operations under `tags:` (a type referencing an undefined tag falls back
to a humanized default). Security is **declared**, not derived from runtime enforcement, so the
projection is stable: the `default_requirement` is the document-level requirement, and a
secured operation (via [`abilities`](authorization.md), a relation `security`, or an action
`ability`) inherits it (a `401`). A read declared `abilities: ['read' => false]` projects
`security: []` (public).

## The `servers` list

Unless `jsonapi.openapi.servers` overrides it, each document's `servers` comes from the
JSON:API server it describes:

- **A configured `base_uri`** (global or the server's own) is the one server URL, as it is
  (`https://api.example.com/api`).
- **An empty `base_uri`** advertises the prefix the server's routes are registered under,
  as a relative URL, so a client resolves `/albums` against the document's host as
  `/api/albums`. Routes registered with no prefix advertise no `servers`. A server whose
  routes sit under two prefixes (say, auto-registered under `api` and placed again with
  `Route::jsonApi()` under `v2`) gets one entry per prefix, sorted, and an unprefixed
  placement beside them adds `/`.
- **A prefix with route parameters** (`{tenant}/api`) becomes a templated URL with a server
  variable whose `default` is the route default for that parameter, set with the server's
  `route_defaults` key:

```php
'servers' => [
    'default' => ['prefix' => '{tenant}/api', 'middleware' => [], 'domain' => null, 'route_defaults' => ['tenant' => 'acme']],
],
```

```json
"servers": [{ "url": "/{tenant}/api", "variables": { "tenant": { "default": "acme" } } }]
```

OpenAPI requires a variable default, so a parameterised prefix without a route default is
left out of `servers` rather than given an invented value.

The list is read from the registered routes, not from a request, so it is the same whether
`optimize` or the first request builds the document. That also means it can't see an app
served below the web root (`/app/index.php`) or a proxy prefix: those are only known per
request. Set `jsonapi.openapi.servers` (or a configured `base_uri`) when the API is reached
through one. In `combined` mode the document lists every server's entries, deduplicated by
URL.

## Per-request customisation {#per-request-customisation}

The document is built once, at `artisan optimize`, so nothing in it can depend on who is
asking. When one deployment serves several hosts that each need their own view of the spec
(absolute `servers` URLs, operations a tenant hasn't paid for, example hosts), implement
`OpenApiServeDecoratorInterface`. It runs every time `docs.json` is served and gets the
`Request`:

```php
use haddowg\JsonApi\OpenApi\OpenApi;
use haddowg\JsonApi\OpenApi\Server;
use haddowg\JsonApiLaravel\OpenApi\OpenApiServeCacheKeyInterface;
use haddowg\JsonApiLaravel\OpenApi\OpenApiServeDecoratorInterface;
use Illuminate\Http\Request;

final class ServersFromHost implements OpenApiServeDecoratorInterface, OpenApiServeCacheKeyInterface
{
    public function decorate(OpenApi $document, Request $request, string $server): OpenApi
    {
        return $document->withServers([new Server('https://' . $request->getHost() . '/api/v5')]);
    }

    public function cacheKey(Request $request, string $server): string
    {
        return $request->getHost();
    }
}
```

Bind it and tag it in a service provider's `register()`:

```php
use haddowg\JsonApiLaravel\JsonApiServiceProvider;

$this->app->singleton(ServersFromHost::class);
$this->app->singleton(FeatureGate::class);
$this->app->tag(
    [ServersFromHost::class, FeatureGate::class],
    JsonApiServiceProvider::OPENAPI_SERVE_DECORATOR_TAG,
);
```

Decorators run in registration order, so the last one tagged gets the last word. `$server`
is the server name, or `[combined]` in combined mode.

Hiding operations works well with the `x-feature` [vendor extension](#vendor-extensions):
mark operations on the resource, then drop the ones the requesting tenant lacks.

```php
use haddowg\JsonApi\OpenApi\OpenApi;
use haddowg\JsonApi\OpenApi\Operation;
use haddowg\JsonApi\OpenApi\Paths;
use haddowg\JsonApiLaravel\OpenApi\OpenApiServeCacheKeyInterface;
use haddowg\JsonApiLaravel\OpenApi\OpenApiServeDecoratorInterface;
use Illuminate\Http\Request;

final class FeatureGate implements OpenApiServeDecoratorInterface, OpenApiServeCacheKeyInterface
{
    public function __construct(private readonly TenantFeatures $features) {}

    public function decorate(OpenApi $document, Request $request, string $server): OpenApi
    {
        $enabled = $this->features->forHost($request->getHost());
        $items = [];
        foreach ($document->paths->items ?? [] as $path => $item) {
            $items[$path] = $item->withOperations(\array_filter(
                $item->operations,
                static function (Operation $operation) use ($enabled): bool {
                    $feature = $operation->extension('x-feature');

                    return !\is_string($feature) || \in_array($feature, $enabled, true);
                },
            ));
        }

        return $document->withPaths(new Paths($items));
    }

    public function cacheKey(Request $request, string $server): array
    {
        // Bump 'v' whenever decorate() changes behaviour.
        return ['v' => 1, 'features' => $this->features->forHost($request->getHost())];
    }
}
```

You only remove operations. After the last decorator the package cleans up what they
orphaned:

- a path item left with no operation is dropped;
- a component (schema, response, parameter, request body, header and so on) that the
  served document referenced before decoration and nothing references now is dropped,
  following `$ref`s through other components;
- a tag definition whose operations all went is dropped.

Components the document never referenced (or that a decorator added) stay, and so does
everything they reference. Security schemes are never touched. Relationship members aren't
removed either: if `albums` keeps its `artist` relationship while the `artists` endpoints
are hidden, the album responses still carry that linkage on the wire, so the `artists`
schemas it points at stay in the document. Hide a relationship in the document only when
you also hide it at runtime.

`schemas.json` has its own interface, `JsonSchemaServeDecoratorInterface`, tagged with
`JsonApiServiceProvider::JSON_SCHEMA_SERVE_DECORATOR_TAG`. It gets the schemas keyed by type
(unset a key to hide a type). The schemas are standalone, so nothing is pruned. The CLI
exporters and the static `public_path` files never run serve decorators: the exported spec
stays the full contract for diffing and codegen.

`artisan optimize` writes what a decorated request needs next to each document: its hash and
the document as serialized value objects, so a request unserializes it rather than
rebuilding. With no serve decorator tagged, the controller never reads that file and serves
the warmed JSON bytes as they are. The serialized copy, the pruning and the ETag all come
from core's `haddowg\JsonApi\OpenApi\Serve` helpers, so the Symfony bundle prunes and tags
a decorated document the same way.

The serialized copy records the installed versions of core and of this package, and a
request ignores it once either changes, building the document instead. That covers a
`composer update` deployed without running `optimize`, since the artifact directory under
`storage/` survives a deploy.

Unserializing is limited to core's OpenAPI value objects, `stdClass` and enums. If an
`example()`, a default or an extension value in your document holds some other object,
`optimize` logs a warning and writes no serialized copy for that document, and a decorated
request builds it instead. List the class to keep the fast path:

```php
// config/jsonapi.php
'openapi' => [
    'serve_allowed_classes' => [App\OpenApi\Money::class],
],
```

Links point into the document as the warmer built it, so a response can carry a
[`describedby`](#links-and-describedby) naming an operation a serve decorator hid from
that client.

### Caching at the edge {#caching-at-the-edge}

`docs.json`, `docs.yaml` and `schemas.json` always send an `ETag` and answer a matching
`If-None-Match` with a `304`. The comparison is weak, so the `W/` prefix a CDN adds when it
compresses the body still matches. How the ETag is computed depends on the decorators:

| Serve decorators | ETag | Cost of a 304 |
|---|---|---|
| none | the warmed artifact's hash, stored beside it | one 32-byte file read |
| all implement `OpenApiServeCacheKeyInterface` | a hash of the artifact hash and every key, in decorator order | that read plus your `cacheKey()` calls |
| any without a key | a hash of the final body | a full decorate and serialise |

The YAML document's ETag is a hash of the JSON one's and the format name, so the two never
share a tag and a 304 for YAML costs the same as one for JSON.

A partial key would let two different documents share an ETag, so one keyless decorator
switches that document kind to the body hash. The key mixes in each decorator's class name,
so adding or removing a decorator changes it; a change inside `decorate()` doesn't, which is
why the example carries a version.

Set `Cache-Control` for the document, schemas and viewer routes with `cache_control`:

```php
// config/jsonapi.php
'openapi' => [
    'cache_control' => 'public, max-age=60, s-maxage=300, stale-while-revalidate=86400',
],
```

It is off by default, which leaves the response `private`. The docs routes are often behind
authentication in production, and a `public` default would let a shared cache hand an
authenticated document to anyone. The responses carry no `Vary` header: the routes don't
negotiate (each route has one format), and a CDN already keys on the host. If a decorator reads anything
other than the host, such as a cookie or an `Authorization` header, keep `cache_control`
private.

The package registers the docs, schemas and viewer routes outside any middleware group, so
they never start a session or queue a cookie, even when your `web` group does. A global
middleware that sets a cookie would still reach them, and a cookie on a `public` response is
something an edge cache must not share, so keep such middleware off these paths when a CDN
should cache them.

## Multi-server

`openapi.multi_server` chooses `separate` (one document per server, per-server routes — the
default) or `combined` (a single union document, requires non-colliding types across servers).
The example uses `separate` and exports both the `default` and `admin` documents.

## Byte-compatibility with the Symfony bundle

Because both integrations implement core's `Metadata/*` contract, the projected document for an
identical domain is byte-identical (bar the `info` block and advertised server URLs, which are
platform-legitimate). The music-catalog workbench exists to prove it: `composer byte-compat`
exports this package's `default` + `admin` documents, normalizes `info`/`servers[].url`, and diffs
them — the diff must be empty. The bundle's documents come from the
`@haddowg/json-api-symfony-specs` npm package each bundle release publishes. See
[workbench](workbench.md#byte-compatibility).

## Warming for production

The [`optimize` pipeline](optimize.md) warms the OpenAPI artifact (and the discovery snapshot)
so production serves a pre-built document with no scan. `jsonapi.openapi.public_path` can also
write static `.json`/`.yaml` for a CDN.
