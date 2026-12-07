# Federation: remote types

Several services can each own some resource types and still read as one API. A server renders
a type another server owns as a **remote type**: its resources link to and include that type's
resources, and the package reads them from their **owner** with the caller's own credentials.
Core's [federation guide](https://haddowg.github.io/json-api/federation/) covers the model:
descriptors, the passthrough serializer, include push-down and the error codes. This page
covers what the package adds: the remote data provider, the transport to the owners, and the
configuration that wires them.

Writes across servers are out of scope. A relation to a remote type is read-only, and
Atomic Operations can't reach one.

## Importing a descriptor

A remote type is registered from a descriptor that core's CLI writes from the owner's OpenAPI
document. Commit it beside your config:

```bash
vendor/bin/json-api remote:import https://catalog.internal/docs.json \
    --types=favorites --owner=catalog --out=config/remote/admin/
```

`--owner` is a name, not a URL. The package maps it to how its reads are sent (below). Check
the committed descriptors against the owner's current document in CI with
`vendor/bin/json-api remote:verify`.

## Configuration

```php
// config/jsonapi.php
'federation' => [
    // Per server name, descriptor files or directories of *.json descriptors.
    'remote_types' => [
        'admin' => [base_path('config/remote/admin')],
    ],

    // Per owner name: an HTTP base URI, or a PSR-15 handler serving it in process.
    'owners' => [
        'catalog' => [
            'base_uri' => 'https://catalog.internal',
            'timeout' => 10,         // seconds a read may take in all (optional)
            'connect_timeout' => 2,  // seconds to wait for a connection (optional)
        ],
        'billing' => ['handler' => App\Federation\BillingOwner::class],
    ],

    // Optional: a RemoteTransportInterface class that replaces the one built from `owners`.
    'transport' => null,

    // The longest URL one read sends, base URI included; longer id lists are split.
    'max_url_length' => 6144,

    // The most parents one partitioned read asks for, the owner's default cap.
    'max_partitions' => 50,
],
```

The package reads the descriptors the first time a request or `jsonapi:optimize` needs them,
and fails on one it can't read, a server name that isn't configured, a type registered twice on
one server, an owner no `owners` entry configures, or an owner entry with both or neither of
`base_uri` and `handler`. With no remote types configured, none of the federation services is
built and no route changes.

Each server registers its own remote types. A type can be remote on one server and owned by
another server of the same application: the remote provider claims a type only for the server
the request runs on, so the owning server keeps reading it through its own provider.

Each relation to a remote type is declared read-only:

```php
HasMany::make('favorites', 'favorites', 'user')->readOnly(),
BelongsTo::make('pinnedFavorite', 'favorites')->readOnly(),
```

`jsonapi:optimize` runs core's `RemoteRelationValidator` over every server and fails on a
writable relation to a remote type, a foreign key the owner can't filter by, or
`admitsLinkage()` on a relation to no remote type. See [optimize](optimize.md).

## The transport

An owner with a `base_uri` is read over HTTP with Laravel's `Http` client, so `Http::fake()`
answers reads in your tests and the client's global middleware applies. Each read is a `GET`
of `/{type}` or `/{type}/{id}` under the base URI, with `Accept: application/vnd.api+json`.
Every read the transport is handed at once goes out together through `Http::pool()`, so they
run concurrently. Inside an include level a read starts sooner, as soon as it is queued
([below](#one-include-levels-reads-go-out-together)). A read that times out or can't connect
counts as an owner that didn't answer. `timeout` and `connect_timeout` are the `Http` client's
own options, per owner; leave them out to keep the client's defaults.

An owner with a `handler` is read in process through core's `InProcessTransport`, which hands
each read to that PSR-15 request handler, built by the container. To serve an owner that is
another server of the same application, use `ApplicationRequestHandler` over an application
instance of its own:

```php
use haddowg\JsonApiLaravel\Federation\ApplicationRequestHandler;

$this->app->singleton(CatalogOwner::class, fn () => new CatalogOwner(
    new ApplicationRequestHandler(fn () => $this->buildCatalogApplication(), '/api'),
));
```

The second argument is the path the owner's routes are mounted under, which the handler puts
in front of each read's path. The second application handles each read through its own HTTP
kernel, routing, middleware, policies and Eloquent scopes, as a deployed owner would. It must
be an application instance of its own: the package keeps per-request state in container
singletons, so a read nested in the application already handling the request would overwrite
that request's state. The handler refuses the application handling the request. While a read
runs, the global container, the facades and Eloquent's connection resolver and event
dispatcher point at the owner's application, and they are put back afterwards. The workbench
music catalog serves its admin server's remote `favorites` this way, with the owner built as
the test builds its own application and sharing its database connection.

To send reads some other way, implement core's `RemoteTransportInterface` and name the class
in `transport`. It receives a list of reads and answers one `RemoteDocument` per read, in
order.

## Forwarded headers

Every read carries the caller's own `Authorization`, `traceparent`, `tracestate` and
`Accept-Language` headers, and nothing else. The owner applies its own access and tenant rules
to the caller's token, so a remote read returns exactly what the caller could read from the
owner directly. A service credential is never used.

Once a server registers a remote type, every JSON:API route runs the
`CaptureFederationContext` middleware, which captures those headers into the
`FederationContextHolder` singleton and starts the remote provider's per-request memory
afresh. A read made with a request in hand forwards that request's headers; one made without,
such as `fetchOne()`, `fetchMany()` or `admitIds()`, forwards the holder's.

## How remote types are read

`RemoteDataProvider` serves every remote type. It joins the provider registry ahead of every
application provider, and the package routes relations into a remote type through it, as it
routes any relation whose related type has a provider of its own. Each read goes to the owner's
own collection or resource path, which the descriptor records, `/{type}` and `/{type}/{id}` for
an owner that serves the type at its name.

- A to-many declared with a foreign key, `HasMany::make('favorites', 'favorites', 'user')`,
  is read as a [partitioned page](pagination.md#partitioned-pages-pagepartition):
  `GET /favorites?filter[user]=1,2,3&page[partition]=user&page[number]=1&page[size]=15`, one
  read for a page of parents, each parent's members and count taken from the owner's
  `meta.partitions`. The foreign key names one of the owner's list filters. The page
  parameters use the keys of the owner's strategy; when the owner offers a pagination menu,
  the strategy that partitions by the key and best fits the page is selected with
  `page[kind]`. When the owner doesn't partition by the key, each parent is read on its own,
  in one batch.
- Such a relation is read a page at a time. A to-many into a remote type with no paginator
  fails `jsonapi:optimize`, since the owner would cut a read of every member at its default
  page size; give the relation or the server a paginator.
- A relation paged by cursor reads each parent with the owner's plain filtered read,
  `GET /favorites?filter[user]=1&page[kind]=cursor&page[size]=15`, since only that answer
  carries the owner's cursors, and its `next` and `prev` links carry those cursors as the
  owner minted them. A later page, `page[after]=…`, passes the cursor back unchanged, and is
  refused for more than one parent at once. Paging by cursor a type whose owner offers no
  cursor pages fails `jsonapi:optimize`.
- A relation whose parent holds the remote ids reads the included targets by id:
  `GET /favorites?filter[id]=4,7`. The model returns a `RemoteResourceObject::identifier()`,
  an id, or a list of either from the relation's attribute or getter.
- A related endpoint reads the same way, with the remote resources as primary data. Its
  `filter[...]` and `sort` go to the owner when the descriptor lists the filter key and the
  sort field, and are refused with `400 FILTERING_UNRECOGNIZED` or `400 SORTING_UNRECOGNIZED`
  before any remote read when it doesn't. The foreign key's own filter is the relation's to
  set, and a relation read by stored ids keeps their order, so it takes no `sort`.
- `fetchOne()` reads `GET /{type}/{id}`. `fetchCollection()` is refused, since a remote type
  has no endpoints here.

An included read sends the owner the part of the include path below the hop that the owner can
finish itself, with the request's `fields[...]` for those types, so `?include=favorites.user`
on a server that serves `public-profiles` itself asks the owner for the favorites and loads the
profiles locally from the linkage the owner returned.

A path that leaves the owner and comes back is read like a local one past that point. The
include walk takes the linkage the owner returned, loads each local target by id through its
type's own provider, under that provider's scopes and the type's `view` gate, and walks on
from there as from any other level: `favorites.user.favorites` loads the profiles locally, then
reads their favorites from the owner again in one partitioned read. The include and scope
checks run over the whole path before any remote read. A local row the caller may not read is
left out of `included` and of the owner's linkage alike, as a local relation leaves it out:
`null` for a to-one and no member for a to-many. Linkage that renders without an include is
checked the same way for the local types a scope, a provider of their own or a `view` gate
could hide.

Every parent is answered, an empty one included. Ids and filter values are split across reads
so that no read's URL, the owner's base URI included, exceeds `max_url_length`. Every resource
of a remote type an owner's answer held is kept for the rest of the request with the fieldset
it was read with, so a later lookup of the same resource sends nothing unless it needs a field
that read left out. A filtered read is always sent.

### One include level's reads go out together

The include walk plans each level before it runs it, and the remote provider defers its reads
([`DefersBatchesInterface`](custom-data-providers.md#deferring-reads-so-a-levels-reads-run-together)).
So every remote read of one include level, across relations and owners, goes to the transport
in one call. For a local `leads` type related to
`campaigns` from one owner and `invoices` from another, `?include=campaign,invoice` sends both
reads in one call, and the reads of each level below go out together too. A request waits on
the slowest owner of each level rather than the sum of them. A request that two relations of a
level queue alike goes out once.

Local relations load in the same steps, and the walk descends into what every step reached
only once the level has settled. So a remote read below a local relation goes out with the
other reads at its depth. If `leads` also relate to a local `agent` that has an invoice,
`?include=agent.invoice,campaign.invoice` reads the campaigns in one call and both sets of
invoices in the next. A read outside an include walk, such as a related endpoint's own read,
goes out at once.

Over HTTP a level's reads don't wait for the level's local relations either. The HTTP
transport starts each read as the walk queues it, on a curl multi handle, and the walk ticks
that handle after each step of the level. When the level settles, its one call to the
transport takes the started reads instead of sending them again and waits for their answers.
curl moves a transfer only when it is ticked, one round trip of the connection or TLS
handshake at a time. Over loopback a read is with its owner before the next local step starts.
Over a network each handshake round trip waits for the next tick, so a read reaches its owner a
step or more later. A request then takes about the longer of the level's local work and its
slowest owner, rather than the two added up. In the package's socket tests, with a local
`agent` that takes 400 ms to load and a `crm` owner that takes 400 ms to answer,
`?include=campaign,agent` takes about 440 ms. Sent only when the level settled, the same read
took about 860 ms.

A started read's `timeout` counts from when the level settles and starts waiting for it, not
from when it started. curl only checks a timeout when it is ticked, and checks it before it
reads what has arrived, so the transport gives a started read no curl timeouts and keeps the
deadline itself. An answer that arrived during a long local step is read when the level
settles. A read that hasn't answered `timeout` seconds after that is cancelled and counts as
an owner that didn't answer, the same as a timeout. No read is sent twice. `connect_timeout`
isn't applied separately to a started read: a connection still being made when the level
settles counts toward `timeout`. A read the walk started that no settle took, as when a request
fails partway, is cancelled when the request ends.

An in-process owner, a PHP without the curl extension, or a `transport` you configure that
doesn't implement `StartsRemoteReadsInterface` gets the level's reads in one call when the
level settles.

### Linkage and `admitsLinkage()`

A relation whose parent holds the remote id renders that id as linkage without a remote read
when the request doesn't include it. The id shows even if the caller may not read the resource
it names. When that matters, declare `admitsLinkage()`:

```php
BelongsTo::make('pinnedFavorite', 'favorites')->readOnly()->withData()->admitsLinkage(),
```

The provider then asks the owner which of the ids the caller may read, with an id-only read
(`GET /favorites?filter[id]=4&fields[favorites]=`), before the linkage renders, and the others
render as `null` or are left out. That costs a remote read whenever the linkage renders, even
when nothing is included.

## Failures

A federated read fails closed:

| The owner answered | The caller answers |
|---|---|
| nothing, a timeout, or a `5xx` | `502 REMOTE_UNAVAILABLE` |
| `401` | `401 AUTHENTICATION_REQUIRED` |
| any other `4xx` | `502 REMOTE_CONTRACT_MISMATCH` |

When the read loaded an include path, the error carries `source.parameter` `include` and the
path in `meta.include`. Neither error names the owner. A contract mismatch means the descriptor
no longer matches the owner, so the provider logs it at error level with the owner, its status,
the read's path and the owner's errors. Run `remote:verify` and import the descriptor again.

Scopes are checked twice, on purpose. With [scope enforcement](scopes.md) on, an include hop
into a remote type the token can't read is refused with `403 INSUFFICIENT_SCOPE` before any
remote read, using the scopes the descriptor copied from the owner. The owner checks the
forwarded token again on its side.

## The OpenAPI document

A server's document carries each remote type's components as the owner emits them, stamped
`x-remote: <owner>`, and no operations for the type. Relations to it project like relations to
a [related-only type](resources.md#related-only-types). In a combined document, a type one of
the servers owns keeps its own definition.

## Next / See also

- [Custom data providers](custom-data-providers.md#remote-types): the provider in the SPI
- [Pagination](pagination.md#partitioned-pages-pagepartition): partitioned pages
- [OAuth scopes](scopes.md)
- [Multiple servers](multi-server-and-testing.md)
