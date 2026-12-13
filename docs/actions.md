# Custom actions

Not everything is CRUD. A **custom action** is a non-CRUD endpoint hanging off a JSON:API type
under the reserved `-actions` segment — "reissue this album", "summarize the catalogue",
"upload artwork". Declare a handler with `#[AsJsonApiAction]`; discovery finds it and
registers its route. The three examples below are the music-catalog
workbench's `albums` actions.

## A resource-scoped action

The default scope mounts `POST /{type}/{id}/-actions/{path}` and resolves the `{id}` to an
entity before the handler runs. On a [singleton](resources.md#singleton-types) it is
`POST /{type}/-actions/{path}` and the entity is the caller's resource; a singleton takes no
collection-scope action.

```php
use haddowg\JsonApiLaravel\Attribute\AsJsonApiAction;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Action\ActionContext;
use haddowg\JsonApiLaravel\Action\ActionHandlerInterface;
use haddowg\JsonApiLaravel\Action\ActionInput;
use haddowg\JsonApiLaravel\Action\ActionInputFactoryInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Response\DataResponse;

#[AsJsonApiResource(relatedOnly: true)]
final class ReissueResource extends AbstractResource
{
    public static string $type = 'reissues';

    public function fields(): array
    {
        return [Id::make(), DateTime::make('releasedAt')->required()];
    }
}

#[AsJsonApiAction(type: 'albums', path: 'reissue', input: ActionInput::Document, inputType: 'reissues', ability: 'reissueAlbum')]
final readonly class ReissueAlbum implements ActionHandlerInterface, ActionInputFactoryInterface
{
    public function newInput(JsonApiRequestInterface $body): object
    {
        return new Reissue();              // the blank object the body is hydrated onto
    }

    public function handle(ActionContext $context): DataResponse
    {
        $album = $context->entity();      // the resolved album
        $input = $context->input();       // the hydrated Reissue from the request body

        // input and entity are independent: apply one onto the other yourself
        $album->released_at = $input->releasedAt;
        // … persist …
        return $context->data($persisted); // rendered through the albums serializer
    }
}
```

```
POST /api/albums/1/-actions/reissue
{"data": {"type": "reissues", "attributes": {"releasedAt": "2001-10-01T00:00:00+00:00"}}}
```

`ability: 'reissueAlbum'` gates it through the package [authorizer](authorization.md#custom-actions).
`input: ActionInput::Document` parses + validates + hydrates a JSON:API document before
`handle()`. A `Document` action must name its `inputType`: the type the request document
holds. Leaving it out fails discovery, naming the action. The usual choice is a type that
exists only to be that input, declared [`relatedOnly`](resources.md#related-only-types) so it
gets no endpoints of its own, and the body is then validated against that type's fields
alone. `inputType` may also be the mount type itself, which validates the body as a full
create of it, required fields and all. A `PATCH` action validates and hydrates the body in
the update context instead, so a field read-only on create can be written and `onUpdate()`
rules apply. Relationships the document carries are checked as a resource write checks them,
their linkage and each member's pivot values included, and every number arrives in its
field's type: a whole number sent as `5.0` to an integer is an `int`.

The input and the resolved entity stay independent: the handler reads both and applies one
onto the other. The input object comes from one of two places:

1. if the handler implements `ActionInputFactoryInterface`
   (`newInput(JsonApiRequestInterface $body): object`), that object is used, which is how a
   type with no persister, such as a related-only one, supplies its blank instance;
2. otherwise the package instantiates via the `inputType`'s persister, which exists when
   `inputType` is a type with a create endpoint, such as the mount `type`.

On an object the persister instantiated, each relationship the body names holds the
related models, as a create of the type would. Each member is loaded through its type's
provider, and one that doesn't exist, or that the provider's scope hides, is a `404`. An
Eloquent model gets them as loaded relations, so `$input->tracks` is a collection of the
named tracks and `$input->artist` the named artist, and nothing lands among its attributes;
any other object gets them through its setter or property, a list for a to-many. A to-many
declared with a foreign key, `HasMany::make('members', 'members', 'team')`, reaches an object
that isn't a model only when its class declares a property or a setter for it. Otherwise the
handler reads the linkage from `$context->request()`, and the object gains no dynamic property.
A relation with a `fillUsing()` hook gets the linkage instead. A to-many declared
`cannotChangeMembership()` is checked first. On an action called on a resource whose
`inputType` is the mount type, the members the body names are compared with the ones that
resource holds now, read as a `PATCH` of it reads them: through the foreign key for a relation
declared with one, and keeping the members the related type's scope hides, so a client
restating the members it can see changes nothing. Restating them passes and adding or removing
one is a `403`. A
collection action has no resource, nor does an action whose input reads as another type, so
it compares them with the blank input, which holds none: any member it names is a `403`, and
an empty list passes. Nothing is saved, so
the related models are left as they are. An input from `ActionInputFactoryInterface` is
hydrated by core alone, so its relationships hold the related ids. Its
`cannotChangeMembership()` to-manys aren't checked at all, since the object the factory builds
is no stored resource to compare them with; the factory or the handler decides what a change
of them means.

A `DataResponse` loads its resources' relations the way a read does, whether the handler
built it with `$context->data()` or by hand, and so does the job resource of an
`AcceptedResponse`. Linkage, `?include` and `?withCount` go through the related type's
provider, so the scope, filter defaults and default order its relationship endpoint applies
hold in the action's document too. A `belongsToMany` with pivot fields renders `meta.pivot` on
its linkage and its included members at every include depth, as it does on a read; see
[pivot data](relationships.md#pivot-belongstomany-data).

A response that mixes types renders through core's `PolymorphicSerializer`. Pass it the
serializer of every type the response may hold as its second argument, and `?withCount`
accepts a relation any of those types counts, with each member rendering its own total.
Built from the closure alone, it counts nothing and every `?withCount` name is a `400`:

```php
$server = $context->server();

return DataResponse::fromCollection([$album, $track], new PolymorphicSerializer(
    static fn(mixed $object): SerializerInterface => $server->serializerFor($object instanceof Track ? 'tracks' : 'albums'),
    [$server->serializerFor('albums'), $server->serializerFor('tracks')],
));
```

## An action that creates a resource

An action that creates the resource it returns, such as duplicating an album, declares
`ActionCreated`. The handler returns `$context->data(...)` as usual and the response is sent
as `201 Created`, so the status cannot drift from the declaration:

```php
use haddowg\JsonApi\OpenApi\Metadata\ActionCreated;

#[AsJsonApiAction(type: 'albums', path: 'duplicate', responds: [new ActionCreated('albums')])]
final readonly class DuplicateAlbum implements ActionHandlerInterface
{
    public function handle(ActionContext $context): DataResponse
    {
        $copy = $context->entity()->replicate();
        $copy->save();

        return $context->data($copy)->withHeader('Location', url('/api/albums/' . $copy->getKey()));
    }
}
```

The `Location` header is optional. The OpenAPI document advertises a `201` with the type's
document and the header. An action that can also answer with an existing resource declares
both `new ActionResource('albums')` and `new ActionCreated('albums')`; its response then stays
`200` unless the handler calls `->withStatus(201)`.

## A collection-scoped, meta-only action

`scope: ActionScope::Collection` mounts `POST /{type}/-actions/{path}` with no id;
`responds: [new MetaResult()]` declares a meta-only `200` response:

```php
use haddowg\JsonApiLaravel\Action\ActionScope;
use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\Response\MetaResponse;

#[AsJsonApiAction(type: 'albums', path: 'summary', scope: ActionScope::Collection, responds: [new MetaResult()], tags: ['Catalog'])]
final class SummarizeAlbums implements ActionHandlerInterface
{
    public function handle(ActionContext $context): MetaResponse
    {
        return $context->meta(['released' => /* … */, 'upcoming' => /* … */]);
    }
}
```

```
POST /api/albums/-actions/summary
```

## A collection action that takes the type's filters

A collection action can take the `filter[...]` parameters its mount type declares for
`GET /{type}`. Set `filters: true` to take all of them, or list the keys it takes. The
handler then reads the matching rows through `$context->filtered()`:

```php
#[AsJsonApiAction(
    type: 'albums',
    path: 'archive',
    scope: ActionScope::Collection,
    responds: [new MetaResult()],
    ability: 'archiveAlbums',
    filters: ['genre', 'releasedRange'],
)]
final class ArchiveAlbums implements ActionHandlerInterface
{
    public function handle(ActionContext $context): MetaResponse
    {
        $archived = 0;
        foreach ($context->filtered()->each() as $album) {
            $album->update(['archived' => true]);
            ++$archived;
        }

        return $context->meta(['archived' => $archived]);
    }
}
```

```
POST /api/albums/-actions/archive?filter[genre]=jazz
```

The request's filters go through the same checks as the collection fetch, before the handler
runs. A key the type doesn't declare is a `400`, and so is a declared key the action doesn't
list. A value the filter's constraints reject is the same `400 FILTER_VALUE_INVALID` the
collection gives, and a filter with a default applies it when the request leaves the key
out. Only the filters the action takes apply their defaults.

A [filter family](eloquent.md#filter-families) the action takes answers its
`filter[<prefix>.<suffix>]` keys here as on the collection, and a
[list filter](eloquent.md#list-filters) takes its array and comma forms. To list a family by
name, give its prefix.

Taking filters also means reading the type's collection, so the invoker runs the type's
`viewAny` gate as `GET /{type}` does, then the action's own `ability`. A caller who couldn't
list the collection gets a `403`.

`filtered()` returns a `FilteredCollection` with two methods:

| Method | Returns |
| --- | --- |
| `query()` | a fresh Eloquent builder on each call, with the filters applied and the model's global scopes in place, and no sort or limit; `null` when the type's provider has no query builder |
| `each(int $batch = 500)` | every matching row in ascending id order, `$batch` keys at a time, each batch's rows then loaded by key |

Both start from the same root query the collection fetch uses, so whatever scope limits
`GET /{type}` limits the action too. Use `query()` for a bulk statement such as
`$context->filtered()->query()?->update([...])`, and `each()` when each row needs its own work.
Calling `filtered()` on an action that takes no filters throws a `LogicException`.

Only a collection action can take filters, so `filters` on a resource-scope action fails
discovery. A listed key the type doesn't declare fails when the routes register, and
`jsonapi:optimize` reports it too, for an application that serves cached routes.

A [custom data provider](custom-data-providers.md#filtered-collections-for-actions) gives
`filtered()` its rows by implementing `QueriesFilteredCollectionInterface`. Without it,
`filtered()` throws a `LogicException` naming the type and the interface.

## A raw-input, `204` action

`input: ActionInput::Raw` relaxes content-type negotiation for a non-JSON:API upload;
`responds: [new NoContent()]` declares a bodyless `204` response:

```php
use haddowg\JsonApi\OpenApi\Metadata\NoContent;
use haddowg\JsonApi\Response\NoContentResponse;

#[AsJsonApiAction(type: 'albums', path: 'artwork', input: ActionInput::Raw, responds: [new NoContent()])]
final class UploadAlbumArtwork implements ActionHandlerInterface
{
    public function handle(ActionContext $context): NoContentResponse
    {
        // read the uploaded file / raw body off the request, attach, persist
        return $context->noContent();
    }
}
```

```
POST /api/albums/1/-actions/artwork
```

A raw action that lists no media types takes a body of any type except
`multipart/form-data`, `application/x-www-form-urlencoded` and `text/plain`. Browsers send
those three cross-origin without a preflight, so an action takes them only when it names
them in `accepts`. A file upload therefore declares
`accepts: ['multipart/form-data']`.

## Choosing the media types an action takes

`accepts` lists the request media types an action takes. Each entry in a plain list is read
in the action's `input` mode. A `mediaType => ActionInput` entry carries its own mode, so one
action can take a JSON:API document or a CSV file:

```php
#[AsJsonApiAction(
    type: 'albums',
    path: 'import',
    scope: ActionScope::Collection,
    inputType: 'album-imports',                                 // the type a JSON:API body holds
    responds: [new MetaResult()],
    accepts: ['application/vnd.api+json' => ActionInput::Document, 'text/csv' => ActionInput::Raw],
)]
```

The request's `Content-Type` picks the entry. A document entry is validated and hydrated into
`$context->input()` as usual; a raw entry leaves the body on `$context->request()`. An action
that reads any media type as a `Document` must name its `inputType`, as a `Document` action
does; leaving it out fails discovery, naming the action and the media type.
`$context->requestMediaType()` returns the media type the body was sent as, lowercased and
without parameters, such as `text/csv`. Wildcards such as `image/*` match, but never one of
the three form types above. A type the action doesn't list is a `415`.

To describe a body in the OpenAPI document, list core's `AcceptedBody` instead of a bare media
type. It is read as a JSON:API document when it is one, and as a raw body otherwise:

```php
use haddowg\JsonApi\OpenApi\Metadata\AcceptedBody;

accepts: [
    new AcceptedBody('application/json', schema: ['type' => 'object', 'properties' => ['score' => ['type' => 'integer']]]),
    new AcceptedBody('image/*', binary: true),
    'text/plain',
],
```

Core projects each entry under the operation's `requestBody.content`, in declared order, and
adds the `415` response. A JSON:API document entry carries the input type's request schema; an
entry with a `schema` carries it inline, or as a component when it names a `DescribesRawBody`
class; any other entry is a binary string, or an open object for `multipart/form-data`
(see [core's OpenAPI docs](https://github.com/haddowg/json-api/blob/main/docs/openapi.md#accepted-request-bodies)).

### Which requests must name their media type

Every `POST` must send a `Content-Type`, even with no body, and so must a `PATCH`, `PUT` or
`DELETE` that has a body. CRUD writes, relationship writes, atomic batches and actions with
`Document` or `None` input take only `application/vnd.api+json` (atomic batches with the
atomic `ext`). Any other type, or none, is a `415`. A `GET`, or a `DELETE` with no body, needs
no `Content-Type`.

A `POST` with no body and the `application/vnd.api+json` `Content-Type` reaches any action,
whatever its `accepts` lists, and the handler sees no body. The JSON:API clients send that
header on every `POST`, and a browser can't send it cross-site without a preflight. A request
that has a body must still match `accepts`.

## The attribute

| Parameter | Purpose |
| --- | --- |
| `type` | the **mount type** — the URL segment the action hangs off, and the default response type |
| `path` | the single `{action}` URL segment |
| `scope` | `Resource` (default, resolves `{id}`) or `Collection` |
| `methods` | HTTP verb allow-list (default `['POST']`) |
| `input` | `None` (default) / `Document` (parse + validate + hydrate) / `Raw` (relaxed negotiation) |
| `inputType` | the type a `Document` request holds: a `relatedOnly` resource, a standalone serializer/hydrator pair or the mount type; required for `Document`, unused otherwise |
| `responds` | the advertised success response(s): a single object or a list of `new ActionResource('type')` (`200` document — default is the mount type), `new ActionCreated('type')` (`201` document, [below](#an-action-that-creates-a-resource)), `new MetaResult()` (`200` meta), `new NoContent()` (`204`), `new Accepted('job-type')` (`202`), `new SeeOther()` (`303`, or a URL with a `mediaType`, [below](#a-download-action-answering-with-a-url)), `new RawResult('text/csv')` (a non-JSON:API body, [below](#a-raw-response-csv-pdf-and-other-bodies)), from `haddowg\JsonApi\OpenApi\Metadata` |
| `ability` | the Gate ability checked before the handler ([authorization](authorization.md)) |
| `server` / `name` / `tags` | server exposure, route-name override, OpenAPI tags |
| `asLink` | expose the action as an ability-aware `links` member on the mount type's resources (resource scope only); a resource's [`ActionLink`](#showing-an-action-link-only-in-some-states) does the same with a condition |
| `accepts` | the request media types the action takes: a list read in `input` mode, or `mediaType => ActionInput` ([below](#choosing-the-media-types-an-action-takes)) |
| `summary` / `description` | the operation's OpenAPI `summary` and `description`; omitted, the generated ones stay |
| `example` | the operation's OpenAPI example: an `OperationExample` replaces the parts it names, `false` emits none, `null` (default) keeps the generated one ([below](#actions-in-the-openapi-document)) |
| `readOnly` / `destructive` / `idempotent` | how safe the action is to call, projected as the operation's `x-safety`; each `null` (default) stays undeclared ([below](#operation-ids-safety-and-extensions)) |
| `extensions` | OpenAPI vendor extensions for the action's operation, keyed by `x-` name, merged over the mount type's `extensions` |
| `scopes` | the [OAuth scopes](scopes.md) every method of the action needs; `[]` for none, `null` (default) asks the scope resolver |
| `deprecated` | marks every method of the action `deprecated` in the [OpenAPI document](openapi.md#deprecation) and sends `Deprecation: true` on its responses |
| `filters` | the mount type's filters a collection action takes: `true` for all, a list of keys, or `false` (default) for none ([above](#a-collection-action-that-takes-the-types-filters)) |

> [!NOTE]
> `asLink` visibility matches invocation **exactly**: `Authorizer::allowsAction()` (which
> decides whether to render the link) simply wraps `authorizeAction()` (which enforces it) in
> a try/catch, so both pass when the action declares no ability. A declared ability that no
> policy or `Gate::define()` answers denies both the call and the link. The scope check reads
> the same scope table as invocation, so a client never sees a link to an action it could not
> invoke, and never loses a link to one it could.

When the server enforces [OAuth scopes](scopes.md), the link also needs the request's grant
to cover every scope the action requires, checked for the method the link names. A token
missing one of them doesn't see the link, just as invoking the action would get a `403`. A
request with no grant isn't checked for scopes, and without a bound
`GrantedScopesProviderInterface` nothing changes.

An `asLink` link's href sits on the same base as the resource's `self` link. That's the
server's `base_uri` when one is configured, or the request host plus the server's route
prefix when it's empty.

### Showing an action link only in some states

`asLink` renders the link whenever the ability and scopes pass. A link that belongs only to some
states, such as completing an upload only while the file is pending, shouldn't move that
state into the ability. The gate would then answer an out-of-state call with a plain `403`
instead of the handler's own error. Declare the link on the resource instead, with core's
`ActionLink`, next to its [declared links](resources.md#declared-links):

```php
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Link\ActionLink;

final class AlbumResource extends AbstractResource
{
    public function links(): array
    {
        return [
            ActionLink::for('download')
                ->when(static fn(Album $album, JsonApiRequestInterface $request): bool => $album->status === AlbumStatus::Released)
                ->describedAs('A short-lived link to the album as CSV, present while the album is released.'),
        ];
    }
}
```

`ActionLink::for()` names a resource-scope action of the resource's own type. The package
still builds the href, the method and the `describedby` from the action, on the server's
link base. It checks the action's `ability` and scopes first, then a
[`ConditionallyLinked`](soft-deletes.md#discoverable-restore-link) handler's
`shouldLink()`, then `when()` with the rendered model and the request, and renders the link
only when all of them pass. `when()` is optional. Prefer it to `ConditionallyLinked` when
the condition belongs to the resource, or needs the request.

Declaring an `ActionLink` implies the link, so the action needs no `asLink: true`. When it
has one anyway, the `ActionLink`'s condition and description apply. `describedAs()`
replaces the generic description of the link in `<Type>ResourceLinks`; the rest of the
schema is unchanged and the condition isn't described.

A resource served on several servers may name an action only some of them expose. A
server without the action neither renders the link nor lists it in its document.
`jsonapi:optimize` fails on these, naming the resource class:

- an `ActionLink` for a path that no server serving the type has a resource-scope action
  for, which is usually a typo;
- a declared link named like an `ActionLink`'s path;
- two `ActionLink`s for one path.

> [!NOTE]
> `responds` replaces the former `outputType` / `outputMeta` / `returns204` params. Migrate
> `outputMeta: true` → `responds: [new MetaResult()]`, `returns204: true` → `responds: [new NoContent()]`,
> and `outputType: 'x'` → `responds: [new ActionResource('x')]`. An **asynchronous** action
> advertises `responds: [new Accepted('job-type'), new SeeOther()]` — see [async writes](async.md).

## A raw response: CSV, PDF and other bodies

An action can answer with a body that is not a JSON:API document. Declare each media type
with a `RawResult` beside, or instead of, its JSON:API responses, and return
`$context->raw()`:

```php
use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\OpenApi\Metadata\RawResult;

#[AsJsonApiAction(
    type: 'albums',
    path: 'export',
    methods: ['GET'],
    scope: ActionScope::Collection,
    responds: [new MetaResult(), new RawResult('text/csv', schema: ['type' => 'string']), new RawResult('application/pdf', binary: true)],
)]
final class ExportAlbums implements ActionHandlerInterface
{
    public function handle(ActionContext $context): MetaResponse|RawResponse
    {
        return match ($context->responseMediaType()) {
            'text/csv' => $context->raw($csv, headers: ['Content-Disposition' => 'attachment; filename="albums.csv"']),
            'application/pdf' => $context->raw($pdfStream),
            default => $context->meta(['count' => $count]),
        };
    }
}
```

Before the handler runs, the request's `Accept` header picks one of the declared media types
(q-values and wildcards count, and JSON:API wins a tie). `$context->responseMediaType()`
returns it, and `$context->raw()` uses it as the `Content-Type` unless you pass another. An
`Accept` the action can't answer is a `406`. A raw body may be a string, a stream resource or
a PSR-7 stream; a stream goes out as a `StreamedResponse`. Returning a raw body in a media
type that wasn't negotiated is a server error. Errors always render as JSON:API documents.
Each `RawResult` appears under the success response's `content` in the OpenAPI document.

## A download action: answering with a URL

An action that hands out a URL, such as a short-lived presigned download link, declares
`SeeOther` with the media type the URL serves. Use `application/octet-stream` when the type
isn't known. The handler returns the URL with `$context->seeOther()` or
`SeeOtherResponse::to()`, and an optional expiry:

```php
use haddowg\JsonApi\OpenApi\Metadata\SeeOther;
use haddowg\JsonApi\Response\SeeOtherResponse;
use Illuminate\Support\Facades\Date;

#[AsJsonApiAction(
    type: 'albums',
    path: 'download',
    methods: ['GET'],
    responds: [new SeeOther(description: 'A short-lived link to the album as CSV.', mediaType: 'text/csv')],
    readOnly: true,
)]
final readonly class DownloadAlbum implements ActionHandlerInterface
{
    public function __construct(private AlbumExports $exports) {}

    public function handle(ActionContext $context): SeeOtherResponse
    {
        return $context->seeOther($this->exports->presignedUrl($context->entity()), Date::now()->addMinutes(5));
    }
}
```

The request's `Accept` decides what the client gets. A request naming
`application/vnd.api+json`, with nothing it lists weighing more, gets a `200` document
carrying the URL as `links.location`, with its `type` and `meta.expiresAt`. A script calling
`fetch()` needs that, since it can't read a `303`'s `Location`. Any other request gets the
`303` to the URL: a link click, a browser's address bar, `curl`, `*/*` or no `Accept` at
all. So the `download` link on each released album, which the album resource declares with
an [`ActionLink`](#showing-an-action-link-only-in-some-states), downloads the file when a
user clicks it. The action
never answers `406`, because it can always send its `303`. Both shapes carry
`Cache-Control: no-store` and `Vary: Accept` unless the handler sets its own, and errors stay
JSON:API documents.

The `mediaType` is the opt-in. A bare `new SeeOther()`, such as an async completion, stays a
plain `303` for every client, and an `Accept` it can't answer is still a `406`. The OpenAPI
document describes both responses of a download action: the `200` location document and the
`303` with its `Location` header. Core's
[location responses](https://github.com/haddowg/json-api/blob/main/docs/responses.md#location-responses)
covers the rest, including `withType()` for a file whose type varies.

## Transactions

An action called with `POST`, `PATCH`, `PUT` or `DELETE` runs in one transaction on a
persister, when that persister implements `TransactionalDataPersisterInterface`. The
transaction opens before the ability gate and commits after `AfterActionEvent`, so it covers
the gate, `BeforeActionEvent`, the handler and everything after it that can still throw before the response
value object is returned. If any of it throws, everything written through that connection is
rolled back: a `save()` in the handler, a write through a persister, a row a listener saved. A
`GET` action runs without one. The synthesized [soft-delete](soft-deletes.md) `restore` and
`force-delete` actions are `POST`s, so they run in one.

The persister is the mount `type`'s, for collection and resource actions alike. When the mount
type has none, as a read-only type may not, the `inputType`'s persister is used, and with
neither the action runs without a transaction. The Eloquent persister's transaction is on its
configured connection, so it covers every model on that connection whichever type the action
mounts on.

Unlike a CRUD write, whose After* events fire once the write has committed, `AfterActionEvent`
fires inside the action's transaction, so a listener that throws there undoes the action.
Rendering the response comes after the commit.

A collection action that works through many rows holds one transaction for all of them, along
with the locks it takes. Nothing it writes commits until it returns.

### Running code after the commit

A rollback can't take back what left the database. A queued job dispatched, a mail sent or an
HTTP call made during the action has already happened when a later step throws, and a worker
may pick up a job before the transaction commits. Hand that work to `$context->afterCommit()`
instead. The callback runs once the action's transaction commits, and a rollback drops it:

```php
public function handle(ActionContext $context): DataResponse
{
    $run = $this->runs->start($context->entity());

    $context->afterCommit(static fn() => ProcessRun::dispatch($run->id));

    return $context->data($run);
}
```

Callbacks run in the order the action registered them, after `AfterActionEvent` and before the
response renders. They follow the commit, not the status code: an action that
[returns an error response](#recording-a-rejection) still commits, so its callbacks run, while
one that throws drops them. A `GET` action has no transaction, so its callbacks run once it
returns, and a throw drops them there too. When the action runs inside a transaction the
application opened, the callbacks
[wait for that one](lifecycle.md#running-code-after-the-commit) to commit. A callback that throws is logged at error level, the
remaining callbacks still run, and the response goes out as it would have.

`afterCommit()` hands the callback to the `AfterCommit` service
(`haddowg\JsonApiLaravel\DataPersister\AfterCommit`), which a `BeforeActionEvent` listener, a
persister or any other service the write calls can inject and call `register()` on. Called outside
any write, `register()` runs the callback at once.

Laravel's own after-commit support still works for queued work: `after_commit` on the queue
connection, or `ShouldQueueAfterCommit` on the job, holds the job until the database
connection's transaction commits. It covers queued jobs and listeners on that connection
only, while `afterCommit()` takes any callable and follows the package's write whichever
persister the action runs on, including one with no transaction.

### Validating before the commit

An action that changes an entity itself, without a CRUD write, can still have that entity's
[before-commit check](lifecycle-hooks.md#validating-before-the-commit) run on it. Queue it with
`$context->validateBeforeCommit()`:

```php
public function handle(ActionContext $context): NoContentResponse
{
    $ledger = $context->entity();
    $ledger->entries()->update(['kind' => 'normal']);
    $context->validateBeforeCommit($ledger);

    return $context->noContent();
}
```

The check runs once the handler has returned and `AfterActionEvent` has fired, inside the
action's transaction, before it commits. A failure rolls back everything the action wrote and
answers the `422` (or whatever the check threw), with each error's pointer dropped, since the
action's document isn't the entity's. Entities a CRUD write inside the action touched are
checked too. An action is never part of an Atomic Operations batch. Queueing an entity
from an action with no transaction, such as a `GET` action, throws a `LogicException`. An
`ActionContext` you build yourself, as a unit test might, queues nothing.

### Recording a rejection

Since 2.17 everything an action saves before it throws is rolled back, and so is what a
`BeforeActionEvent` listener saved. An action that records a failure and then throws loses the
record. Take an action that completes an upload: it marks the file failed when the upload
doesn't check out, saves it, then throws to answer `422`. Before 2.17 the mark stayed in the
database. Now the throw rolls it back, and the file looks as though nothing happened.

Return the error instead of throwing it. A response value object returned from `handle()`
commits the transaction, so the mark is kept and the client still gets the error document:

```php
public function handle(ActionContext $context): NoContentResponse|ErrorResponse
{
    $file = $context->entity();

    try {
        $this->uploads->complete($file);
    } catch (UploadRejected $rejected) { // your own JsonApiExceptionInterface
        $file->status = FileStatus::Failed;
        $file->save();

        return ErrorResponse::fromException($rejected);
    }

    return $context->noContent();
}
```

The callbacks it registered with [`afterCommit()`](#running-code-after-the-commit) run as
well, since the transaction committed, so register only what should follow the recorded state,
or register after the check passes.

Throw only when nothing the action saved should survive. Eloquent keeps no identity map, so a
rollback detaches nothing: the authenticated user and every other model instance stay as they
are in memory. A model the action saved keeps the attributes it was saved with and still counts
as stored after the rollback, so read it again before using it.

## `ActionContext`

The handler's single argument carries everything resolved for the call. Its shape drives the
OpenAPI projection so the generated document matches what the handler returns.

| Method | Returns |
| --- | --- |
| `entity()` | the resolved entity at resource scope, `null` at collection scope |
| `input()` | the hydrated input object for a `Document` body, otherwise `null` |
| `request()` | the PSR-7 `JsonApiRequestInterface`; a `Raw` body and uploaded files are read off it with `getBody()` / `getUploadedFiles()` |
| `requestMeta()` | the request's top-level `meta`, validated and typed against what the handler declares for the method ([below](#declaring-request-meta)), or empty when it declares none |
| `writtenMeta()` | the typed top-level `meta` and, for a `Document` input, the typed `data.meta`, empty when its input type declares no `resourceMeta()` for the write |
| `requestMediaType()` | the media type the body was sent as, lowercased and without parameters, or `null` when the request declared none |
| `responseMediaType()` | the media type negotiated from `Accept` for the response ([raw responses](#a-raw-response-csv-pdf-and-other-bodies)) |
| `queryParameters()` | core's parsed `QueryParameters` for the request |
| `server()` | the resolving core server the request was dispatched to |
| `descriptor()` | the action's resolved declaration |
| `serializer()` | the serializer for the action's response type (the mount type unless `responds` names another) |
| `filtered()` | the rows the request's filters select, for an action declaring `filters` ([above](#a-collection-action-that-takes-the-types-filters)) |
| `afterCommit($callback)` | runs `$callback` once the action's transaction commits, or drops it on a rollback ([above](#running-code-after-the-commit)) |
| `validateBeforeCommit($entity)` | runs `$entity`'s before-commit check before the action's transaction commits ([above](#validating-before-the-commit)) |

`request()` is the request as the client sent it, so its body keeps each value as written,
a whole number sent as `5.0` included. The typed, normalised values come from the hydrated
`input()`, the values a field's `fillUsing()` or `deserializeUsing()` hook receives, and
`requestMeta()`.

And the response builders:

| Builder | Response |
| --- | --- |
| `data($entityOrList)` | a `200` resource or collection document, rendered through `serializer()` |
| `meta([...])` | a `200` meta-only document |
| `noContent()` | a bodyless `204` |
| `accepted($pollUrl, $job = null)` | a `202` with `Content-Location`, optionally rendering the job ([async writes](async.md)) |
| `seeOther($url, $expiresAt = null)` | a `303`, or a location document for a `SeeOther` declared with a `mediaType` ([above](#a-download-action-answering-with-a-url)) |
| `raw($body, $contentType = null, $status = 200, $headers = [])` | a non-JSON:API body ([above](#a-raw-response-csv-pdf-and-other-bodies)) |

A handler may also return core's `ErrorResponse` to render a JSON:API error document.

### Declaring request meta {#declaring-request-meta}

A handler declares the members of its request's top-level `meta` per HTTP method by
implementing core's `DeclaresActionRequestMetaInterface`. The method comes in an
`ActionRequestMetaContext`, which carries no request, since the OpenAPI document reads the
declaration with none:

```php
use haddowg\JsonApi\Resource\ActionRequestMetaContext;
use haddowg\JsonApi\Resource\DeclaresActionRequestMetaInterface;
use haddowg\JsonApi\Resource\Field\Boolean;

#[AsJsonApiAction(type: 'notes', path: 'archive', methods: ['POST', 'GET'], responds: [new MetaResult()])]
final class ArchiveNote implements ActionHandlerInterface, DeclaresActionRequestMetaInterface
{
    public function requestDocumentMeta(ActionRequestMetaContext $context): iterable
    {
        return $context->is('POST') ? [Boolean::make('silent')] : [];
    }

    public function handle(ActionContext $context): MetaResponse
    {
        $silent = $context->requestMeta()['silent'] ?? false;
        // …
    }
}
```

A call sending a member the declaration does not name, or a value it refuses, is a
`422 VALIDATION_FAILED` at `/meta/<member>`, and the action's operation offers that code in
the OpenAPI document. A `Document` input's `data.meta` is validated and applied against its
input type's `resourceMeta()`, as a create of that type is, or an update for a `PATCH`. An
action taking a raw body carries no JSON:API `meta`, so declaring request meta on one fails the
boot.

## Actions in the OpenAPI document

Each action projects an operation under its mount type's tag (or its own `tags`). A secured
action carries its security requirement; its `responds` set becomes the advertised success
responses (a `200` document or meta, `204`, `202`, `303`). An action that takes its type's
filters lists their `filter[...]` parameters exactly as the collection fetch does. Its
`summary` and `description` are generated from the path and mount type unless the attribute
sets them:

```php
#[AsJsonApiAction(
    type: 'albums',
    path: 'publish',
    summary: 'Publish an album',
    description: 'Sets the album status from the request and returns the updated album.',
)]
```

The operation also gets an example request and response, built from the declared examples of
the input and response types' fields. `example` replaces or removes it:

```php
#[AsJsonApiAction(
    type: 'albums',
    path: 'summary',
    scope: ActionScope::Collection,
    responds: [new MetaResult()],
    example: new OperationExample(responses: [200 => ['meta' => ['albums' => 12]]]),
)]
```

See [operation examples](openapi.md#operation-examples).

### Operation ids, safety and extensions

An action's operation id is `action.<type>.<path>`. An action that answers to more than one
method gets one id per method, with the lower-case method appended, so an action declared
with `methods: ['GET', 'POST']` projects `action.albums.preview.get` and
`action.albums.preview.post`. Both methods share one route, so the route name and any `asLink`
link stay the same.

`readOnly`, `destructive` and `idempotent` tell a client whether a call changes anything,
whether it can lose data, and whether repeating it is harmless. The ones you declare land on
the operation as one `x-safety` object, and an action that declares none gets no `x-safety`:

```php
#[AsJsonApiAction(
    type: 'albums',
    path: 'export',
    methods: ['GET'],
    scope: ActionScope::Collection,
    readOnly: true,
)]
```

`extensions` adds vendor extensions to the action's operation only. They merge over the
mount type's `#[AsJsonApiResource(extensions: ...)]`, and the action's value wins on a shared
key. Keys need the `x-` prefix, and `x-oai-` and `x-oas-` are reserved, the same rules as the
type-level `extensions`.

Discovery checks every type's actions, per server, so a declaration that would produce a
broken document stops the application booting, and `jsonapi:optimize` refuses to cache it.
The error names the handler class. Discovery rejects:

- one path declared at both the resource and the collection scope, since both would get the
  same operation id;
- a path that reads as one of the type's other operation-id words once case and punctuation
  are dropped, such as `fetch-one` or `update`;
- two actions on one type whose ids differ only in case or punctuation, such as `reindex`
  and `re-index`;
- an action declared both `readOnly` and `destructive`.

The synthesized soft-delete `force-delete` action declares itself destructive.

See [action safety](openapi.md#action-safety-x-safety) for how the document carries these.
