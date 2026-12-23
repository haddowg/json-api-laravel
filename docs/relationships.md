# Relationships

Declare a relation on a resource and you get its linkage, its `self`/`related` links, the
related and relationship endpoints, `?include`, and (for a countable relation) `?withCount` —
all by convention. The relation name maps to an Eloquent relationship method on the model. The
relation DSL is core's — see core
[relations](https://github.com/haddowg/json-api/blob/main/docs/relations.md); this page covers
the Laravel behaviour around it.

## Declaring relations

Relations are fields. To-one is `BelongsTo`; to-many is `HasMany` / `BelongsToMany`;
polymorphic is `MorphTo` / `MorphToMany`:

```php
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;

BelongsTo::make('artist', 'artists');            // to-one → the `artists` type
HasMany::make('tracks', 'tracks')->countable();  // to-many, countable
```

The second argument is the **target type** (the JSON:API type of the related resource), which
need not equal the relationship method name — `BelongsTo::make('publicOwner', 'public-profiles')->storedAs('owner')`
reads the `owner` relation but renders the curated `public-profiles` type (one model, two
types).

## Describing a relation

`describedAs()` describes a relation in the [OpenAPI document](openapi.md), as it does a
field. `describedAsOnWrite()` adds a second text for a client writing the relation: what a
write does, who may send it, what it sets off.

```php
BelongsToMany::make('tracks', 'tracks')
    ->describedAs('The tracks on the playlist, in play order.')
    ->describedAsOnWrite('Changing the tracks rebuilds the playlist\'s artwork.');
```

Neither changes a response. The document shows the write text, or the `describedAs()` text
when there is none, wherever the relation is written:

- beside the relation's property under `relationships` in a create or update request, and
  in an atomic `add` or `update`
- after the generated sentence of the relationship `PATCH`, `POST` and `DELETE`, which
  always says whether the operation replaces, adds or removes

The related and relationship `GET` operations, the resource schema and the relation's
`<Type><Rel>Relationship` component keep the `describedAs()` text. Core's
[describing a relation](https://github.com/haddowg/json-api/blob/main/docs/relations.md#describing-a-relation)
has the full table.

## The endpoints

For each relation you get, gated by exposure flags:

```
GET    /api/albums/1/tracks                    # the RELATED resource(s)
GET    /api/albums/1/relationships/tracks      # the linkage
PATCH  /api/albums/1/relationships/artist      # replace a to-one
POST   /api/albums/1/relationships/tracks      # add to a to-many
DELETE /api/albums/1/relationships/tracks      # remove from a to-many
```

A relationship write applies the change inside the persister's transaction and, before it
commits, validates the changed parent against its
[entity-level constraints](validation.md#after-a-relationship-write). A violation is a `422`
that rolls the change back.

## The related endpoint's target must be registered on the server

`GET /api/albums/1/artist` returns an `artists` resource object as primary data, so the
server serving it needs a serializer for `artists` and the OpenAPI document needs its
field inventory. A relation that exposes its related endpoint to a type the server does
not register is therefore a configuration error, and `jsonapi:optimize` fails the deploy
over it (the OpenAPI export refuses too, whichever runs first). Three ways out:

- register the related type on that server as well;
- point the relation at a **reduced second type** that is registered — the workbench does
  this with `public-profiles` beside the admin-only `users`, both backed by the same
  `User` row;
- declare the relation **linkage-only** with `withoutRelatedEndpoint()`. The linkage
  `{"type": "users", "id": "1"}` asserts no shape, so an unregistered target is fine
  there; the `related` link is omitted so nothing points at the 404. Give it `->exampleId('1')`
  so its OpenAPI examples have an id to show, since the server has no `users` `Id` example
  to take one from.

A type reached only as linkage never needs registering. It is exposing the endpoint that
makes the claim.

## Linkage, links, and load state

Every relation renders `self`/`related` links by convention (`withoutLinks()` opts out).
Whether linkage `data` is rendered depends on load state: a lazy to-many emits links-only
without forcing a fetch (`dataOnlyWhenLoaded()`), driven by a storage-aware load-state seam —
on Eloquent, `relationLoaded()`. An empty to-one renders `data: null`.

The seam is `RelationshipLoadStateInterface`. The service provider binds
`EloquentRelationshipLoadState` for it unless the application has bound one of its own, so a
to-many of an Eloquent model renders links only until one of these holds:

- it is included, or declared `withData()`;
- the relation is loaded on the model, by `$with`, an eager load or a hook;
- the same request wrote it, so the response to a write renders the linkage it set.

A `HasOne` follows the same rule: it renders links only until it is included, declared
`withData()`, loaded on the model or written by the request. The Symfony bundle applies
the rule to what Doctrine holds, and Doctrine loads the inverse side of a one-to-one with
its parent, so a `HasOne` over that side renders there and renders links only here.

That covers a pivot `BelongsToMany` as well. Its `meta.pivot` comes with its `data`, and
nothing reads the pivot rows otherwise. A relation read through a foreign key is lazy in the
same way whatever serves its parent.

So is a computed to-many or `HasOne`, one declared with `extractUsing()` and no Eloquent
relation method behind it. It renders links only, and its closure never runs, until it is
included, declared `withData()` or written through its `fillUsing()` hook in the same request:

```php
HasMany::make('similar', 'albums')
    ->extractUsing(fn (Album $album): iterable => $this->recommender->similarTo($album))
    ->readOnly()
    ->withData(), // run the closure and render the linkage on every read
```

One with no links to render, declared `withoutLinks()` or exposing neither endpoint, always
renders its `data`, since a relationship object can't be empty.

Two kinds of relation render their linkage with no include and no `withData()`:

- An owner-side to-one, `BelongsTo` or `MorphTo`. A stored key is already on the model, and a
  computed one runs its closure once per parent.
- An identified polymorphic relation, a `MorphTo` or `MorphToMany` declared with
  `identifiedBy()`, `identifiedByColumns()` or `identifiedByRows()`. The stored type and id
  pair is its value, so there is nothing to load later. `identifiedByRows()` reads the link
  rows of the whole page of parents in one query.

A parent that is not an Eloquent model, such as a plain object an in-memory or custom
provider serves, holds its relations in memory, so each of them counts as loaded and renders
its linkage.

To render every to-many's linkage on every read, as the package did before it bound a load
state by default, bind the one that reports everything loaded:

```php
use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApiLaravel\Serializer\EveryRelationLoaded;

$this->app->singleton(RelationshipLoadStateInterface::class, EveryRelationLoaded::class);
```

Each rendered to-many then loads in one batch per relation for the page.

A to-many whose members are read through a provider renders only the linkage the include
batcher loads before the document renders: one whose related type has its own provider, one
with a read order, and one whose related endpoint folds in a filter default. If the batcher
left it lazy, it renders links and no `data`, even when an attribute or a hook loads the
relation on the model afterwards, since that relation query skips the provider's scope and
the filter defaults. Declare it `withData()` or include it to render its linkage. Included and
always-emitted linkage fold in the same filter defaults as the related endpoint, so they list
the members it serves with no `filter` sent, the set `?withCount` counts. A relation that
[drops those defaults](#dropping-the-related-types-filter-defaults) drops them on all of these.

### Rendered to-manys show their first page

Wherever a to-many's `data` renders, included or declared `withData()`, it is the
[first page](pagination.md#included-relationships-show-their-first-page) its related endpoint
serves under the relation's paginator, and its `links` carry `first`, `next` and, for a counted
page, `last`. `included` holds the same members. A paginated to-many the model happens to hold
loaded still renders only its first page, since the load-state seam never reports it loaded.
Declare `withoutPagination()` on a relation whose whole set should render. A relation
[read through a foreign key](#relations-read-through-a-foreign-key) shows its first page
whatever serves its parent.

## `?include`

Compound documents assemble through a provider-agnostic batcher over the SPI (not top-level
`with()` — [eloquent](eloquent.md#include-batching--spi-not-with)):

```
GET /api/albums/1?include=artist,tracks
GET /api/users/1?include=playlists.owner
```

- **Default includes** — a resource renders includes for an id request with no `?include` via
  `getDefaultIncludedRelationships()` (the example's `albums` rides `artist`). An explicit
  `?include` suppresses the default.
- **Depth cap** — `?include` depth is bounded by `jsonapi.max_include_depth` (a resource
  overrides it); the example caps at 2.
- **Path whitelist** — `getAllowedIncludePaths()` restricts the dotted paths from a root type
  (the example's `users` allows `playlists`, `playlists.owner`, `library` but not
  `playlists.tracks` → `400`).
- **Excluded paths** — `getExcludedIncludePaths()` is the opposite list, for a root type that
  allows nearly everything. A listed path and everything below it is a `400`, so
  `['playlists.tracks']` also refuses `playlists.tracks.album`. It composes with the
  whitelist, checks only requested paths so a default include still renders, and drops the
  excluded paths from the OpenAPI `include` parameter.
- **Loops in the OpenAPI document.** The OpenAPI `include` parameter follows relation loops
  within the depth cap. It walks into the same type at most twice after the root, and lists
  the hop after that without walking it. A `runs` type with a `retryOf` relation back to
  `runs` lists `retryOf`, `retryOf.retryOf` and `retryOf.startedBy` under a cap of 2, and a
  self-referencing `friends` lists `friends.friends.friends` but nothing deeper, however
  high the cap. Each relation back to the same type multiplies the list, so for a type with
  several of them, or a loop between two types, exclude the paths clients don't need with
  `getExcludedIncludePaths()` or lower `maxIncludeDepth()` to keep the enum small.
- **Relationship endpoints** — `GET /api/albums/1/relationships/artist` renders linkage only,
  never an `included` member, but it still checks `?include`. Its paths start at the parent,
  as in the spec's `GET /articles/1/relationships/comments?include=comments.author`, and a
  path naming a relationship the parent's tree doesn't have is a `400`
  `INCLUSION_UNRECOGNIZED`, checked before the parent loads. A `PATCH`, `POST` or `DELETE`
  that answers with its linkage checks `?include` the same way, before it writes. A
  write-only relation's mutation answers `204` with no document, so it ignores `?include`,
  as a delete does.
- **Per-relation opt-out** — `cannotBeIncluded()` keeps `?include=favoritable` a `400` while
  the related/relationship endpoints still render (the example's `favorites.favoritable`).
  Pass it a `fn($model, $request): bool` closure to decide per request instead. The closure
  runs as each resource renders, so it applies only to requests that render the relation,
  and the OpenAPI document still lists the path.

### Computed relations

A relation can take its value from a closure instead of a relation method:

```php
BelongsTo::make('creator', 'users')
    ->extractUsing(static fn(Import $import): ?User => $import->createdBy),
```

The closure runs once per parent, whether the relation is included or renders only its
linkage, and a closure returning `null` renders `data: null`. It never runs for a lazy
to-many or `HasOne` that [renders links only](#linkage-links-and-load-state). When it reads an Eloquent
relation as a property, the batcher turns on Eloquent's relationship autoloading for the
parents first, so that read loads for the whole page in one query rather than once per
parent. A read through the method, `$import->createdBy()->first()`, still queries per parent.
Autoloading stays on for those models for the rest of the request. A parent the caller may not
read the relation on runs no closure.
[Computed relations and relationship autoloading](eloquent.md#computed-relations-and-relationship-autoloading)
has the details.

## `?withCount` (the Countable profile)

A `countable()` to-many can report its size from the primary request, pushed down as a `COUNT`
(no materialisation):

```
GET /api/albums/1?withCount=tracks     # → relationships.tracks.meta.total
```

Opt in by negotiating the Countable profile. A relation that is not `countable()` (the
example's count-free `orderedTracks` pivot) returns a `400` to `?withCount`.

The count works wherever a resource renders: a collection, a fetched resource, the resource a
create, an update or an action answers with, and a to-one related read. The OpenAPI document
offers `withCount` on each of those operations with the countable relations of the type it
renders, and offers `_self_` only where there is a collection to total.

When the primary data mixes types, as on a polymorphic to-many's related endpoint, a name is
accepted when at least one member type counts it. Each member renders its own `meta.total`
for that relation, a member whose type has no such relation renders none, and nothing is
summed. `GET /api/libraries/1/items?withCount=tracks` puts a total on the album and none on
the track or the artist. A name no member type counts is still a `400`.

## Relation-scoped filters, sorts, and pagination

A relation may declare filters/sorts/pagination that apply only to *its* endpoint, distinct
from the related resource's own set:

```php
BelongsTo::make('artist', 'artists')
    ->withFilters(Where::make('name', 'name'));

HasMany::make('tracks', 'tracks')
    ->paginate(PagePaginator::make()->withDefaultPerPage(2))
    ->withFilters(Where::make('longerThan', 'length_seconds', '>')->integer())
    ->withSorts(SortByField::make('duration', 'length_seconds'))
    ->countable();
```

### Dropping the related type's filter defaults

A filter default on the related type narrows every read of a to-many to that type: its linkage,
`?include`, `?withCount`, the related and relationship endpoints and a
[Relationship Queries](#the-relationship-queries-profile) window. A relation that should list
every member drops them with `withoutFilterDefaults()`:

```php
// TrackResource declares Where::make('explicit')->asBoolean()->default(false)
HasMany::make('tracks', 'tracks')->withoutFilterDefaults('explicit'),

// drops every default the related type declares
HasMany::make('allTracks', 'tracks')->withoutFilterDefaults(),
```

With keys, only those defaults stop applying; with none, all of them do. The filters stay, so
`filter[explicit]=true` on `/albums/1/allTracks` still narrows the members, and `/tracks` keeps
its defaults. A default the relation declares on its own `withFilters()` filter still applies.

Route registration and `jsonapi:optimize` refuse a key that isn't a defaulted filter of the
related type, in core's `RelationFilterDefaultsValidator` wording. A polymorphic relation needs
the key defaulted on one of its related types. A to-many left with no default, no read order
and no scoping provider reads its linkage off the model relation again, batched across the page
like any other.

### A relation's default read order

A to-many can declare the order its members read in when the request names no `sort`, with
`defaultSort()`. For that relation it replaces the related type's own `defaultSort()`, which
still orders a relation that declares none. A requested `sort` replaces either.

```php
HasMany::make('books', 'books')
    ->defaultSort(new SortDirective(SortByField::make('year'), descending: true));

BelongsToMany::make('picks', 'books')
    ->fields(Integer::make('rank'))
    ->defaultSort(new SortDirective(SortByField::make('rank'), descending: false));
```

The order holds on every path that reads the members: the related endpoint, the relationship
endpoint, the linkage of an `?include` or a `withData()` relation, with include batching on or
off, and a Relationship Queries window, offset or cursor. Linkage loads through the provider in
one ordered query per relation for a page of parents. A pivot key orders by the join table's
column, and a Relationship Queries window on the Eloquent provider also takes a pivot field as
its `sort`, though not as a filter. Route registration and `jsonapi:optimize` refuse a key the
relation doesn't accept, and a pivot key, or a sort whose `->through()` path starts with
`pivot`, whose related type's provider doesn't query the join, as on the in-memory provider,
which holds no pivot data. The OpenAPI
document gives the relation's own order as the `sort` parameter's `default` on both
endpoints; the related type's fallback isn't projected there.

On the Eloquent provider an `orderBy` on the relation method is the relation's order when
nothing else orders it. A requested sort or the relation's own order, its `defaultSort()` or its position, replaces it,
and the related type's `defaultSort()` follows it, so the method's order comes first.

### Positioned relations

`positionedBy()` keeps a to-many in the order clients send. It names a stored `Integer` field:
a pivot field on a `BelongsToMany` or an identified `MorphToMany`, or a `readOnly()` field of the
related type on a `HasMany`.

```php
HasMany::make('songs', 'songs')->positionedBy('slot'), // SongResource: Integer::make('slot')->readOnly()

BelongsToMany::make('favourites', 'songs')
    ->fields(Integer::make('position'))
    ->positionedBy('position'),
```

A replace, by `PATCH` on the relationship or as linkage in a whole-resource write, gives each
member its index in the linkage from `0`. On a join, members a scope hides from the caller keep
their rows and follow the linkage. An add appends the new members after the highest position,
and a remove leaves gaps. Clients never set a position: it is read-only in `meta.pivot` and as an
attribute. The relation reads in position order unless it declares a `defaultSort()`.

Positions are usually unique per owner, so both providers write them in core's two passes: every
row that moves is first parked past the positions in use, then each takes its final position,
and a unique owner and position index never sees two rows at one position. The Eloquent
persister writes a `hasMany` position on the related row and a join position on the pivot row.
An identified `MorphToMany` declared with `identifiedByRows()` and no `fillUsing()` takes its
positions from core's link-row write plan: the persister deletes the dropped rows, parks the movers, updates the kept
rows and inserts each new row straight at its final position, so the position column can be
`NOT NULL` under the unique index. Those passes run after the before-update hooks, as the
next paragraphs describe. One whose `fillUsing()` hook writes it, declared with an
`identifiedBy()` closure or with `identifiedByRows()`, leaves its rows to the hook, and the
positions are written onto them afterwards. An Eloquent row that hook
creates is inserted at once, before Laravel can give it a position, so the hook must create it
with an empty position and that form's position column must be nullable. The in-memory witness holds
no join pivot, so route registration and `jsonapi:optimize` refuse a positioned `BelongsToMany`
whose related type it serves.

## The Relationship Queries profile

Order and narrow a relation's linkage from the **primary** request (not the related
endpoint), opt-in by negotiating the profile:

```
GET /api/albums/1?relatedQuery[tracks][sort]=duration&relatedQuery[tracks][filter][longerThan]=200
```

Windowing per parent uses the SQL push-down described in
[eloquent](eloquent.md#windowed-relationship-queries--sql-push-down-only). A relationship
endpoint query it cannot honour is a `400`, never silently ignored.

The family applies to every response that renders resources of one type: a collection or
single read, a create answering `201` or an update answering `200` with its resource, a
related read of a relation over one type, and a custom action answering with a resource. Its
paths are relations of that rendered type, addressed by name. A to-many over one type takes
`sort` and `filter`, a to-one over one type takes `filter` only, and each uses its related
endpoint's vocabulary. Any other path is a `400` `QUERY_PARAM_UNRECOGNIZED`: a dotted path, a
polymorphic relation (a `MorphTo` or `MorphToMany`, even over one type), a write-only relation,
or a `sort` on a to-one. The OpenAPI document lists `relatedQuery` on exactly these operations,
through one `<Type>RelatedQuery` parameter component per rendered type that names each
addressable relation and its vocabulary.

On a related read the paths name relations of the related resource, never the target, so
`GET /api/tracks/1/album?relatedQuery[album][filter][title]=…` doesn't filter the album: it is a
`400` unless albums declare an `album` relation. The endpoint's own `filter` narrows the target.

A response rendering several types has no type to address, so every path on it is that same
`400`: a related read of a polymorphic relation, and an action answering with resources of more
than one type. A delete, a relationship read or mutation, and an action answering without a
resource render no resources and ignore the family. A create or update checks its
`relatedQuery` before it writes anything, so an unknown path, sort or filter key, or a mistyped
filter value fails the request with the same `400` and leaves nothing stored.

## Pivot (`belongsToMany`) data

A `BelongsToMany` over a join table with columns renders them as `meta.pivot`, validates and
upserts them through linkage `meta`, and exposes author-declared pivot filters. The example's
`playlists.orderedTracks` carries `position`/`weight`/`addedAt`:

```php
BelongsToMany::make('orderedTracks', 'tracks')
    ->fields(
        Integer::make('position')->required()->min(1),
        Integer::make('weight')->compareWith('position', Comparison::GreaterThanOrEqual),
        DateTime::make('addedAt')->storedAs('added_at')->readOnly(),
    )
    ->withFilters(
        Where::make('position', 'pivot.position')->integer(),
        Where::make('weight', 'pivot.weight')->integer(),
    )
    ->paginate(PagePaginator::make()->withDefaultPerPage(2));
```

`position` is required-on-create, `weight` is a second writable pivot field constrained
`weight >= position`, and `addedAt` is server-owned (`readOnly`). Pivot fields are merged into
the payload **before validation**, so cross-field rules see them.

`meta.pivot` is a closed object: a member no pivot field names is a `422` at its pointer, such as
`/data/0/meta/pivot/colour`. One `AdditionalProperties::make()` entry among the fields opens it.
Its `of()` field validates each extra member, and its `fillUsing()` hook receives a new instance
of the relation's pivot model with the extra members, so it can set the columns that keep them:

```php
BelongsToMany::make('items', 'items')->fields(
    Integer::make('position'),
    AdditionalProperties::make()->of(Integer::make('*'))
        ->fillUsing(static function (ShelfItem $row, array $members): ShelfItem {
            $row->extras = $members;

            return $row;
        }),
);
```

`meta.pivot` renders on the related endpoint, the relationship endpoint and the `200` linkage a
relationship mutation answers with. Reads of a resource, a collection or a related endpoint,
polymorphic ones included, create and update responses, atomic results among them, and a
custom action's response, its `202` job resource included, also render it on every member of
the relation's linkage wherever that linkage carries data, at any depth of `?include`: on each
linkage member of `GET /playlists/1?include=orderedTracks`, of an include that reaches
`orderedTracks` through other relations, and on each track those include. Whatever makes the
data render, the pivot comes with it: an `?include`, `withData()`, a relation already loaded on
the model, or a sparse fieldset naming a relation whose data renders. A linkage that renders
links only reads no pivot. The stored values
come from the join row the include's own query loads with each member, so they cost no extra
query. A member that comes back without its row, such as one a provider reads without the join,
takes its values from one batched read for every parent in the document
([custom data providers](custom-data-providers.md)). A track two playlists include appears once
in `included`, so its `meta.pivot` there is one playlist's, while each playlist's linkage
carries its own.

The related type's provider reads the stored fields on every path, so they all render the same
values. The in-memory provider keeps each pivot row beside its parent: a relationship write, a
create or update carrying the relationship, and an atomic operation store the fields each
member's `meta.pivot` sends, and every read renders them. A relation with stored pivot fields
whose related type's provider reads no pivot rows fails the boot and `jsonapi:optimize`, naming
the relation, the type, the provider and `PivotAwareProviderInterface`, which it must implement.

Each member's `meta.pivot` carries every pivot field a response may show for that member:
core's `BelongsToMany::readablePivotFieldsFor($request, $member)`, which leaves out a field that
is hidden or write-only for the request. A member whose every field is left out still carries
`"pivot": {}`. A relation that declares only an `AdditionalProperties` entry renders no pivot. A field's `hidden(when:)` predicate receives the
related member (the track here, an Eloquent model or whatever the provider returns), so it
can hide a value for one member and show it for another:

```php
Integer::make('position')->hidden(static fn(mixed $track): bool => Accessor::get($track, 'explicit') === true),
```

A field the join row holds no value for renders as `null`, which is what the response pivot
schema in the [OpenAPI document](openapi.md) promises when it lists the field as `required`.
A member the provider returns no pivot row for is a data integrity fault: the response fails
with a reported `500` naming the type, the relation, the parent and member ids and the
provider, and in debug the error's meta says the same. A relation whose fields are all computed
has no row to miss.
A `Date`, `DateTime` or `Time` pivot field renders in its format (ISO 8601 with an offset for
a `DateTime` by default), and a `DateTime` follows the server's
[`output_timezone`](configuration.md#output_timezone). The pivot model doesn't have to cast
the column: one it leaves uncast is read the way a `datetime` cast would read it, in the
app's timezone.

Each stored pivot field is also a sort key (`?sort=-position`), and the declared pivot filters apply
on the related endpoint, the relationship endpoint, a Relationship Queries
`relatedQuery[<relation>][filter]` window on an include, and the `?withCount` total that window
reports. The endpoints page at the relation's paginator, and both read each member's pivot row in
the same query as the page, so `meta.pivot` costs no extra query. The Eloquent provider resolves the `pivot.` prefix against the join table.
A provider that doesn't query the join, such as the in-memory one, answers a pivot sort or
filter key with a `400`, and so a filter or sort whose `->through()` path reaches a pivot row;
see [the in-memory provider](custom-data-providers.md#the-in-memory-provider) for each case.

Declare a value constraint on each pivot filter (`->integer()` above). Core types an
unconstrained filter's OpenAPI value from the single column it targets, and `pivot.` means
nothing to it — the prefix is this package's Eloquent convention — so a pivot filter without
one documents as the plain `string` every query parameter is on the wire, not as the integer
or date its column really holds. The constraint buys both a `400` on a mistyped value and
the narrower OpenAPI type.

The relationship filters can start from the pivot row too, through the relations its pivot
model declares. A `pivot.` prefix on the relationship or path makes `WhereHas`,
`WhereDoesntHave`, `WhereThrough` and `WhereThroughIn` test the row that links this parent to
each member, not the member itself. The relation needs a pivot model, named with `->using()`:

```php
BelongsToMany::make('placeholders', 'placeholder-definitions')
    ->fields(Str::make('defaultOverride')->storedAs('default_override')->nullable())
    ->withFilters(
        WhereDoesntHave::make('unused', 'pivot.targets'),            // filter[unused]: no target on this template's row
        WhereThrough::make('targetName', 'pivot.targets.name'),      // filter[targetName]=header
        WhereThroughIn::make('target', 'pivot.targets')->uuid(),     // filter[target]=<id>,<id>
    ),
```

`GET /campaign-templates/7/placeholders?filter[unused]` lists the definitions template 7 uses
whose row on template 7 has no targets. A definition shared with another template where it does
have targets is still unused here, which a filter on the definition itself can't express. The
provider builds the `EXISTS` the way Eloquent's `whereHas` does from the pivot model, so it
correlates to the join row the query already holds. A path that ends on one of the row's
relations compares the key of the model it reaches, decoded through the encoder of the type that
model serves. The relation's related type and the type declaring the relation name the models
they serve, so another type over the same model with a different encoder doesn't matter there;
a model several types serve with different encoders, none of them named, is refused at route
registration and `jsonapi:optimize`. When no type with an encoder serves that model, a value-object cast on its key,
such as a binary UUID cast, stores the value; a primitive, enum, encrypted or JSON cast leaves
it as sent. A related type that stores one of its own relations as `pivot` would make the
prefix ambiguous, so route registration and `jsonapi:optimize` refuse a pivot relation that
declares such a filter over it. These filters apply
where the pivot column filters do.

`WhereThrough` and `WhereThroughIn` are deprecated. Their `pivot.`-prefixed paths move to
[`->through()`](https://github.com/haddowg/json-api/blob/main/docs/filters.md#reaching-a-pivot-row)
with a leading `pivot` segment, and the existence filters move with them:

```php
->withFilters(
    WhereDoesntHave::make('unused', 'targets')->through('pivot'),
    Where::make('targetName', 'name')->through('pivot.targets'),
    WhereIdIn::make('target')->through('pivot.targets')->acceptsList(),
    Where::make('override', 'defaultOverride')->through('pivot'),  // a pivot field
)
```

The migrated filters apply on the same endpoints and match the same rows, and both forms follow
the same read rules. Each relation the path walks reaches a type, the one serving the model the
pivot model's relation targets: that type's global scopes hide rows from either form, and a
caller who may not read it, or may not read the relation the filter runs under, gets a `403`
from either. Ids decode through that type's encoder in both. The pivot model's relations back
to the parent and to the member reach the parent type and the relation's related type, even when
another type serves the same model. Any other pivot model relation targeting a model no
registered type serves, or several types serve, reaches no type whose rules apply, so route
registration and `jsonapi:optimize` refuse a filter reaching it in either form, naming the
filter and its path. Register one type for that model, or move the filter to a `->through()`
path that doesn't reach it. See
[paths through a pivot row](eloquent.md#paths-through-a-pivot-row).

### A type linked to itself

A join table can link a model to itself, such as seats placing one writer beside another.
Declare one Eloquent `belongsToMany` per direction, each naming its own foreign and related
pivot keys, and a relation for each:

```php
public function peers(): BelongsToMany
{
    return $this->belongsToMany(Writer::class, 'seats', 'owner_id', 'peer_id')->withPivot('rank');
}

public function followers(): BelongsToMany
{
    return $this->belongsToMany(Writer::class, 'seats', 'peer_id', 'owner_id')->withPivot('rank');
}
```

The Eloquent provider takes the parent side from the relation's foreign pivot key and the
member's from its related pivot key, never from the models the keys point at, so each relation
reads, counts, filters, includes and writes its own side of a seat. A pivot model's relations
back to the parent and to the member are told apart by the key each `belongsTo` uses.

A relation can also name its sides in `through()`, as the Symfony bundle needs for an
association entity linking a type to itself. Here a name is the pivot key of its side or
a `belongsTo` of the pivot model on that key:

```php
BelongsToMany::make('peers', 'writers')
    ->through(Seat::class, parent: 'owner_id', related: 'peer_id')
    ->fields(Integer::make('rank')),
BelongsToMany::make('followers', 'writers')
    ->through(Seat::class, parent: 'peer', related: 'owner')   // Seat::peer() and Seat::owner()
    ->fields(Integer::make('rank')),
```

The names change nothing the provider reads, since the Eloquent relation already decides
the sides. A name that isn't its side's key, or a `belongsTo` on it, fails route
registration and `jsonapi:optimize`, naming the relation, the key its side uses and the
pivot table, so a declaration shared with the bundle can't say one thing and do another.
A relation that names no side isn't checked.

### Computed pivot fields

A pivot field declared with `computed()` or `computedUsing()` is computed: it has no column,
so it needs no `withPivot()` column and no pivot model, and its value comes from its hook.
The hook receives core's `PivotEdge`, never the pivot model. The edge holds the parent model
as `parent`, the related member as `related`, and the link's stored pivot values, keyed by
field name, as `pivot`:

```php
BelongsToMany::make('tracks', 'tracks')
    ->fields(
        Str::make('label')->computedUsing(
            static fn(PivotEdge $edge): string => $edge->parent->title . ' / ' . $edge->related->title,
        ),
    ),
```

A relation whose pivot fields are all computed runs over any Eloquent `belongsToMany`, a bare
join table included, and its `meta.pivot` renders wherever a stored one does: the related
endpoint, the relationship endpoint, a mutation's linkage and an include at any depth. A relation mixing stored and computed
fields reads the stored ones off the pivot model and computes the rest.

Computed fields don't depend on storage, so every provider renders them, beside the stored
fields the provider reads.

A computed pivot field is read-only. A write that sends it in linkage `meta` ignores it, as it
ignores a `readOnly()` field, even when the field is not declared `readOnly()`, and the
request pivot schema in the [OpenAPI document](openapi.md) leaves it out. It has no column, so
it is not a sort key, and a pivot filter can't target it.

A stored pivot field with an `extractUsing()` hook is not computed. As on an attribute, the
hook changes only how the field is read: it keeps its column in `withPivot()`, is written from
linkage `meta`, sorts and filters on its column, and appears in the request pivot schema. Its
hook receives the same `PivotEdge`, so it reads the stored value from `$edge->pivot`. Each value
is in the form the response renders, on every provider: a date is the string the field renders
in the server's output zone:

```php
Integer::make('weight')->extractUsing(
    static fn(PivotEdge $edge): ?int => \is_int($edge->pivot['weight'] ?? null) ? $edge->pivot['weight'] * 100 : null,
),
```

A `serializeUsing()` hook on a pivot field is not consulted.

## Identifier meta

Core's `identifierMeta()` adds parent-aware `meta` to each linkage identifier a relation
renders: the role a member plays, say, which belongs to the link rather than to the member. It
works the same on every provider, because the resolver computes the values itself. Pass
`fields:` to describe what it returns, and the served [OpenAPI document](openapi.md) types each
linkage identifier's `meta` with those members instead of leaving it open:

```php
HasMany::make('members', 'users')
    ->identifierMeta(
        fn(Team $team, User $member, $request): array => ['role' => $team->roleOf($member)],
        fields: [Str::make('role')->guaranteed()],
    ),
```

The relation gets a `<Type><Rel>IdentifierMeta` component, and on a `belongsToMany` it sits
beside `pivot` in the same `meta`. The fields only describe the shape: the resolver still
produces the values, so return them in their wire form. They are read-only, so a write never
sends them, and a member named `pivot` is refused. See
[core `relations.md`](https://github.com/haddowg/json-api/blob/main/docs/relations.md) for the
full reference.

## Relations read through a foreign key

A `HasMany` or `HasOne` declared with a foreign key, its third argument, is read through the
related type's field or to-one relation that holds the parent's id, never off the parent model.
The workbench music catalog's `stations` are served by
[`StationProvider`](../workbench/app/MusicCatalog/Provider/StationProvider.php) from a fixed
list, with no database behind them, and their plays are stored rows:

```php
// workbench/app/MusicCatalog/JsonApi/StationResource.php
HasMany::make('plays', 'plays', 'station'),
```

`GET /stations/kexp/plays`, `GET /stations/kexp/relationships/plays`,
`GET /stations?include=plays`, `withData()` linkage, `?withCount=plays`, offset and cursor
pages, a `relatedQuery` and the related type's filter defaults are all the plays whose `station`
is the station's id, as the `plays` type's provider scopes them. Each read covers the whole page
of parents: the Eloquent provider runs it as one `WHERE station IN (...)` keys query with the
related model's global scopes applied, cut per parent with `ROW_NUMBER()` like any rendered first
page, then loads those rows by key, and one grouped query for a count. A cursor page bounded by `page[after]` or `page[before]` is
read one parent at a time. The in-memory provider matches its stored rows the same way.

Use it wherever the parent can't hold the relation: a singleton or computed type served by a
[custom provider](custom-data-providers.md), or a model with no relation method for the rows
that point at it. Once declared, the foreign key decides every read of the relation even when
the parent's model has a relation method for it, and the load-state seam never reports it
loaded, so a lazy one renders links only until it is included.

The foreign key names a stored field of the related type holding the parent's id, the parent's
wire id decoded through its id encoder, or a to-one relation to the parent's type, which on
Eloquent is a `BelongsTo` of the related model. Route registration and `jsonapi:optimize` check
it, and check that the related type's provider reads through foreign keys
(`ReadsByForeignKeyInterface`) and, when the parent can be written, that its persister writes
them (`WritesForeignKeysInterface`). The Eloquent and in-memory providers and persisters
implement both.

A relation with no foreign key on a type no Eloquent model serves reads what the parent model
holds. A to-many's pages, counts and both endpoints are cut in memory from the model's value,
unless the parent type's provider batches or counts the relation itself, and a `HasOne` reads
its target off the model. When the related model has global scopes that read can't apply them
to the parent's members, so `jsonapi:optimize` refuses a to-many into it unless it declares a
foreign key or `extractUsing()`. The exception is a to-many that no request reads, which needs
neither:

- A `writeOnly()` relation on a type whose operations leave out `Update` is set only by a create,
  and nothing renders it. With `Update`, replacing its members reads the current ones, so it is
  still refused.
- Every relation of a `relatedOnly` type that no relation targets and no action answers with is
  never read. Such a type is only ever an action's `inputType`, hydrated from the request
  document.

The refusal names the foreign key, `extractUsing()` and `writeOnly()`. A `belongsToMany` with
stored pivot fields reads its pivot rows through the parent's model, so `jsonapi:optimize`
refuses it on such a type.

### A foreign key through a polymorphic owner

When the related rows point back through a `MorphTo`, declare the inverse on each type it can
hold with core's [`MorphMany` or `MorphOne`](https://github.com/haddowg/json-api/blob/main/docs/relations.md#a-foreign-key-through-a-polymorphic-relation),
naming that `MorphTo`:

```php
// NoteResource
MorphTo::make('owner', ['posts', 'videos'])
    ->identifiedByColumns(type: 'owner_type', id: 'owner_id', typeMap: ['post' => 'posts', 'video' => 'videos']),
MorphTo::make('author', ['posts', 'videos']),

// PostResource
MorphMany::make('notes', 'notes', 'owner'),
MorphMany::make('authoredNotes', 'notes', 'author'),

// VideoResource
MorphOne::make('note', 'notes', 'owner'),
```

They build the same `HasMany` and `HasOne` as naming the `MorphTo` as a third argument, and route
registration and `jsonapi:optimize` refuse one whose member isn't a `MorphTo`. On Eloquent the
`MorphTo` may be identified either way:

| The `MorphTo` | What its `MorphMany` or `MorphOne` reads |
|---|---|
| `identifiedByColumns(type: 'owner_type', id: 'owner_id')` | the rows whose `owner_type` holds a value naming the parent's type and whose `owner_id` holds its key |
| no columns, over the note model's `morphTo()` method | the rows whose morph type column holds the parent model's morph class and whose morph id column holds its key |
| no columns, over a method that isn't a `morphTo()` | refused at route registration and `jsonapi:optimize` |

A post's notes never include a video's note with the same id. Every read the foreign key decides
scopes on both columns: the related and relationship endpoints, includes, `withCount`, offset and
cursor pages, a `relatedQuery`, and the `WhereHas`, `WhereDoesntHave` and `->through()` filters
that reach through the relation. An `identifiedByColumns()` id column may hold a parent's storage
key or its wire id, a UUID in either letter case, and the reads match any of them. A write sets
the type column to the first value naming the parent's type, or the parent's morph class, and the
id column to its key, and clears both on a row that leaves. A UUID stored in mixed case isn't
matched.

The included first pages and the counts of a whole page of parents stay one query each, and
the pages' rows one load by key. When a
parent's forms differ only in letter case, the window partitions and the count groups by the id
column in lower case. When an id encoder makes them differ beyond case, such as a prefixed wire id
beside the integer key it encodes, each parent's page is read on its own.

Naming the id column's field instead, `HasMany::make('notes', 'notes', 'ownerId')`, fails route
registration and `jsonapi:optimize`, since that column holds the ids of posts and videos alike.
An Eloquent `morphTo` stores the parent model's morph class, so the parent's type must be served
by an Eloquent model, or route registration and `jsonapi:optimize` refuse it. A `HasMany` with no
foreign key over the parent model's own `morphMany()` method needs none of this, since Eloquent
scopes its type column itself.

A filter that reaches through a relation read through a foreign key is one correlated `EXISTS`
comparing the foreign key column with the outer row's key as each stores it, so a polymorphic id
column holding wire ids of a type whose id encoder changes them doesn't match there. The
in-memory provider walks the same relation through the related type's provider. A `->through()`
sort has no join to read such a relation by on Eloquent, so `jsonapi:optimize` refuses a sort
reaching through one there. The in-memory provider sorts through it as it filters.

### Writing through a foreign key

A relationship write of a relation declared with a foreign key never reaches the parent type's
persister. The related type's persister sets the foreign key on the rows the linkage names and
clears it on the rows that leave:

- a replace points the linked rows at the parent and clears the members it leaves out;
- an add points the linked rows at the parent, taking each from any parent it had;
- a remove clears the linked rows that are members, and leaves any other row alone.

A relation that also declares `fillUsing()` is written by the hook instead: the foreign key
is neither set nor cleared, no move is gated through it, and the OpenAPI document offers no
`REMOVAL_PROHIBITED` or `FULL_REPLACEMENT_PROHIBITED` for it.

A field takes the parent's id as storage holds it, and a to-one relation takes the parent
itself. The members are the ones the relation's reads serve, so a replace leaves alone a row
the related model's global scope hides. A write that would clear a foreign key whose column is
`NOT NULL` is refused with the `403` of the mutation that drops the member, linkage naming a row
the related type's provider doesn't serve is a `404`, and a row taken from another parent needs
the `update` ability on that parent or on the row, as any [moved member](#relationship-mutations-and-prohibitions)
does. `readOnly()`, `cannotReplace()` and the other gates and `cannotChangeMembership()` work as
on any relation, `cannotChangeMembership()` comparing against the rows the reads serve. The
write runs in the parent write's transaction with the related persister's own transaction
joined to it, inside an Atomic Operations batch as well. A foreign-key relation in a create
body is written once the parent exists, since its id is what the rows hold.

## Relationship mutations and prohibitions

A relation can prohibit a full-replacement or a removal:

```php
BelongsToMany::make('playlists', 'playlists')->cannotReplace()->countable()->withData();
```

`cannotReplace()` makes a `PATCH …/relationships/playlists` (full replacement) a `403`
(FullReplacementProhibited); `cannotRemove()` makes a `DELETE` a `403`. A to-one cleared
with `null`, at its relationship endpoint or embedded in an update, is a removal as well, so
`cannotRemove()` refuses it with `REMOVAL_PROHIBITED`. A `readOnly()`
relation refuses all three the same way, since a relationship mutation is an update of the
parent, and the OpenAPI document lists no mutation operations for it. `readOnly(fn …)` is
judged per request, so the document keeps them. A read-only relation named in a create or
update body is skipped, unless the server
[rejects read-only relationships](configuration.md#reject_read_only_relationships). Embedded
belongs-to-many writes in a whole-resource `POST` are applied after the parent is created, since the join row needs the parent's key.

Every relationship write checks its linkage before anything is stored: a create, an update,
each relationship endpoint and atomic operations, to-one and to-many. Each related id must be a
row its type's provider serves, read through the same scope its type's own endpoint reads
through: an Eloquent global scope on the related model (soft deletes included), or a
[provider that scopes its rows](custom-data-providers.md#a-provider-that-scopes-its-rows). An id
no row holds, or one the scope hides, is a `404` (`RESOURCE_NOT_FOUND`), and a full replacement
leaves the hidden members attached. A `DELETE` naming a missing id is the same `404`, while
removing an existing row the parent doesn't hold changes nothing. Each type is asked once per
write, through `AdmitsIdsInterface` or `FetchesManyInterface` when its provider implements
either, and through `fetchOne()` when it implements neither or for an id the batch left out.
A type no provider serves has nothing to check against.

On a `HasMany`/`HasOne` (the foreign key is on the related row, so a row has one parent),
adding a row that another parent holds moves it. The move is allowed when the caller passes the
relation's mutate ability (or the type's `update` policy) for the parent the row leaves, or the
related type's `update` policy for the row itself. A row with no parent needs the latter.
Anything else is a `403`, and nothing is written. A parent of another type, which a polymorphic
relation can name, answers to its own type's `update` policy.
Once the check passes, a [`BeforeMemberMoveEvent`](lifecycle.md#moving-a-member-between-parents)
fires for the row, so a listener of yours can refuse the move for its own reason.
A row whose own to-one to its parent is declared `cannotReplace()` can't be moved at all. The
write is a `403` `MEMBER_MOVE_PROHIBITED` before any of those checks: see
[a member that may not change parent](lifecycle.md#a-member-that-may-not-change-parent).
The same check runs for a relation written by a `fillUsing()` hook, before the hook. It judges
the linkage the request sends, not what the hook writes, so a hook that never actually moves the
row is still refused when the caller lacks the ability. A relation declared with a foreign key
and a hook is exempt, since nothing moves through its key. On the in-memory provider the check
loads a member no parent holds through the persister's
[related-object resolver](custom-data-providers.md#the-in-memory-provider), so a persister without
one fails the write with a `LogicException` saying to construct it with a resolver.
Removing a row the parent doesn't hold changes nothing. Removing one whose foreign key column
is `NOT NULL` is a `403` (`REMOVAL_PROHIBITED`, or `FULL_REPLACEMENT_PROHIBITED` for a
replacement that would drop it), since the row can't be left without a parent. Storage raises
that refusal when the write is stored, after an update's before hooks.

### Fixing a to-many's members

`cannotChangeMembership()` keeps a to-many's members as they are while still letting a client
reorder them:

```php
BelongsToMany::make('tracks', 'tracks')->cannotChangeMembership(),
```

A replacement, by `PATCH …/relationships/tracks` or as the relation's linkage in a
whole-resource `PATCH`, must list exactly the members the parent holds now. Order and repeats
don't matter. Adding or leaving out a member is a `403` `MEMBERSHIP_CHANGE_PROHIBITED`,
pointing at [the linkage](#where-a-refusal-points). A `POST` or `DELETE` to the relationship endpoint gets
`ADDITION_PROHIBITED` or `REMOVAL_PROHIBITED`, and the OpenAPI document drops those two verbs
and keeps `PATCH`. A create sets the members freely. Pass a closure,
`cannotChangeMembership(fn (Playlist $playlist, $request): bool => $playlist->public)`, to fix
them only where it returns `true`. It is judged per request, so the document keeps every verb.

Both reference providers read the current members through the relation itself: the Eloquent
relation method (the relation's `storedAs()` name, else its name) or the in-memory property,
each member's id taken from its type's serializer, so an encoded id compares in its wire
form. An identified `MorphToMany` compares its stored pairs. Members a scope hides count as
held, the same as a full replacement keeps them attached, so a client only lists the members
it can see. A custom persister needs nothing extra: the handler runs the check before it calls
`mutateRelationship()`.

### Writing a relation through `fillUsing()`

A relation with a `fillUsing()` hook writes its own linkage. The hook runs in place of the
persister's relationship write on every path: an embedded relationship in a `POST` or `PATCH`,
the `…/relationships/{name}` endpoints and atomic operations. The resource's save then persists
what the hook set. A to-one hook receives the `ToOneRelationship`; a to-many hook receives the
`ToManyRelationship` and the endpoint's mode as `$data['mode']`, so it can add, remove or
replace:

```php
MorphTo::make('target', ['boards', 'cards'])
    ->fillUsing(static function (Pin $pin, ToOneRelationship $linkage): Pin {
        $pin->target_kind = $linkage->resourceIdentifier?->type;
        $pin->target_key = $linkage->resourceIdentifier?->id;

        return $pin;
    });
```

The hook gets wire ids, so a type with an id encoder decodes them itself. Validation, the
`cannot*` prohibitions, the policy gates and the related-id check above still run first, so an
id no row holds is a `404` before the hook runs. A hooked relation in a `POST` applies
before the insert, like an attribute. The response to a create, an update or an action renders
the linkage of each relation a hook wrote, lazy ones included, read after the write is stored.

### Where a refusal points

`FULL_REPLACEMENT_PROHIBITED`, `ADDITION_PROHIBITED`, `REMOVAL_PROHIBITED`,
`MEMBERSHIP_CHANGE_PROHIBITED` and `RELATIONSHIP_TYPE_INAPPROPRIATE` point at the linkage they
refuse, and where that is depends on the body:

| Raised for | `source.pointer` |
| --- | --- |
| linkage in a create or update body, or an action's document | `/data/relationships/<name>` |
| the body of the relationship's own endpoint | `/data` |
| a relationship operation in an Atomic Operations batch | `/atomic:operations/<n>/data` |
| linkage in a resource operation in a batch | `/atomic:operations/<n>/data/relationships/<name>` |

A relationship endpoint's body is `{"data": <linkage>}` with no `relationships` member, so
the resource form would point at nothing there. The handler rethrows any of the five raised
while it handles a relationship endpoint or a relationship operation in its endpoint form,
whoever raised it: its own guards, a persister or a listener. A persister or listener of your
own can keep throwing `new FullReplacementProhibited($name)` on either path.

## Hidden relations

`hidden()` keeps a relation out of every response. `hidden(fn ($model, $request) => …)`
decides per parent and request:

```php
BelongsTo::make('reviewer', 'users')->hidden(fn ($post) => !Auth::user()?->can('review', $post));
```

When the predicate holds, the relation is left out of the resource, and its related and
relationship `GET`s answer `404` (`RELATIONSHIP_NOT_EXISTS`), the same as an undeclared
relation, so it reads as absent everywhere. The mutation endpoints still find it and keep their
own `403`s.

## Write-only relations

`writeOnly()` makes a relation accept writes and never show up on a read:

```php
BelongsTo::make('approver', 'users')->writeOnly();
```

A client can still set it in a create or update body and through `PATCH`, `POST` and
`DELETE` on `…/relationships/approver`, which answer `204` because the response can't echo
linkage it must not show. It never appears in a response's `relationships`, `?include`,
`?withCount` and `relatedQuery[approver]` are a `400`, and the related and relationship `GET`s
are a `404`. Reads also skip it in storage: a write-only `BelongsTo` is not eager-loaded and a
write-only to-many is never windowed, counted or pivot-queried. The OpenAPI document drops it
from the read schema and lists no read endpoint for it, while the create and update schemas
and the mutation endpoints keep it.

`writeOnly(fn ($request) => …)` decides per request. When the predicate holds, that request
treats the relation as write-only in the same way. The OpenAPI document still describes it
as readable, since it is on other requests.

## Polymorphic relations

- **`MorphTo` (to-one)** — the member's type is resolved from the related object.
  On Eloquent it is a native `morphTo`; the example's `favorites.favoritable` points at a
  track, album, or artist.
- **`MorphToMany` (to-many)** — a mixed collection where each member renders through its own
  per-type serializer. Where the Doctrine reference *throws*, the Eloquent reference **resolves
  it natively** (`morphedByMany` over one polymorphic pivot) — the over-parity headline. The
  example's `libraries.items` mixes tracks + albums + artists:

```php
MorphToMany::make('items', ['tracks', 'albums', 'artists'])
    ->extractUsing(static fn(mixed $library): array => $library->libraryItems());
```

A polymorphic to-many carries no shared filter/sort vocabulary, so `?filter`/`?sort` on its
endpoint are a `400` while `?page` slices. `?withCount` counts a relation on each member whose
type declares it countable, as [above](#withcount-the-countable-profile).

A `MorphTo` or `MorphToMany` is polymorphic however many types it lists. Declared over one type,
it is still served and documented as polymorphic: the OpenAPI document shows its linkage and
related resource as a one-member union, and its endpoints answer `?filter`, `?sort`, `?page`
and `?withCount` exactly as they would with several types. Adding a second type later
only adds a member to the union. A relation that should take the related type's query
parameters is a `BelongsTo` or `HasMany`.

The documented `include` enum follows the same rule. A single-type `MorphTo::make('pin', ['tags'])`
is listed as `pin`, but no path through it is, so `pin.owner` is not in the parent's enum and
`GET /posts/{id}/pin` documents no `include` parameter, as for a relation over several types.
A request may still send those includes. While there is one type the server knows the
vocabulary, so `?include=pin.owner` and `GET /posts/{id}/pin?include=owner` still work.

Over several types, a path below the relation is recognised when any of its types declares
the next segment, and an object whose type lacks it renders without that relationship. So
`?include=feature.owner` on posts whose features are authors and tags includes the tags'
owners and renders the authors without `owner`, whichever types a page holds. The include
safeguards still apply in full, however the path is reached:

- `GET /posts/{id}/feature` holds the target to its own type's excluded include paths and
  maximum include depth, as `GET /authors/{id}` would, and to its allowed include paths for
  the paths its type can serve, those whose first segment is a relation it declares.
- A page that may mix types, such as `GET /posts/{id}/related`, applies every type's
  safeguards: each type's allowed and excluded paths judge the paths it can serve, and the
  smallest of the types' depth caps holds.
- A segment any of the types declares `cannotBeIncluded()` is refused below the relation,
  even on a page holding only types that allow it.

### A `MorphTo` stored as a type and id

A parent that stores its target as two plain columns, rather than through an Eloquent
`morphTo`, declares `identifiedBy()` and the relation reads the pair instead of the target:

```php
MorphTo::make('target', ['advertisers', 'agencies'])
    ->identifiedBy(static fn(mixed $campaign): ?array => $campaign instanceof Campaign && $campaign->target_id !== null
        ? [$campaign->target_type, $campaign->target_id]
        : null),
```

The closure returns the JSON:API type and the target's key, or `null` for an empty relation.
A column that stores some other name for the type maps it to the JSON:API type in the closure.
The model needs no relation method for it.

When the pair is two attributes of the model, name them instead and the linkage renders from
them the same way, with `typeMap` mapping stored aliases to JSON:API types:

```php
MorphTo::make('target', ['advertisers', 'agencies'])
    ->identifiedByColumns(type: 'target_type', id: 'target_id', typeMap: ['advertiser' => 'advertisers', 'agency' => 'agencies']),
```

The in-memory provider then compares those attributes for a
[`WhereMorph`](eloquent.md#whether-a-column-is-set-and-polymorphic-identifiers) filter, which on
Eloquent reads the model's `morphTo` relation when it has one. The example's
`favorites.favoritable` declares both. The id attribute may hold the target's storage key or its
wire id, and the linkage, the related read, the include and the filter accept either.

Unless the relation is `readOnly()`, a write through it sets both attributes, on an update, a
create or the relationship endpoint, when the model has no relation method of that name. The
type attribute takes the first `typeMap` key naming the target's type, or the type itself, and
the id attribute the target's key as its row stores it. A target whose type declares an id
encoder is written as its wire id instead, so a key such as 16 raw bytes never lands in a text
column. Empty linkage clears both, and a target no row holds is a `404`.

Whether linkage needs a query depends on whether the target's type is guarded on the server.
A type is guarded when something other than a row's existence decides whether a read shows it:
a global scope on its model, a data provider of its own that may scope or hide rows, or a `view`
check that can refuse a row, through a policy, a declared ability or a Gate ability. The answer
is worked out once per server and type and kept.

- An unguarded type's linkage renders from the pair with no query. A list of ten campaigns that
  target only unguarded types is one query, where a native `morphTo` lazy-loads each target to
  learn its type.
- A guarded type's targets load whenever the linkage renders, included or not, in one query
  per guarded type for the whole page through that type's provider, the read
  `GET /advertisers/{id}` makes. A target that read doesn't return, or that the `view` check
  refuses, renders as `null` linkage, the same as any guarded to-one. Unguarded types in the
  same relation keep rendering their pairs.
- `?include=target` loads every type's targets the same way, and a target the read doesn't
  return renders as `null` linkage and is left out of `included`, whatever the type's guard.
  So a pair naming an unguarded type whose row is gone renders as stored without the include
  and as `null` with it. The include stays `null` because a client that asked for the target
  expects a full resource in `included`, not a bare identifier. A stored id names a row, so
  a served type must be able to load the rows its pairs name, and a type with no rows to load
  shouldn't be served. Includes below the target, such as `target.owner`, are loaded as usual.
- The relationship endpoint, `GET /campaigns/{id}/relationships/target`, follows the same rule
  as linkage. The related endpoint, `GET /campaigns/{id}/target`, fetches the one target
  through its type's provider and renders `data: null` for an empty pair or a hidden target.

A read permission the relation itself declares, a string `security(read:)` or a
`view{Relation}` ability, is checked against the parent: when it refuses, the linkage is `null`
whatever the pair says. It also makes every declared type that a provider serves guarded for
that relation, so when it allows, each pair's target loads before the linkage renders and a
target no row holds renders as `null`, on the relationship endpoint too. A bool
`security(read: true)` checks nothing and guards nothing.

A pair naming a type the relation doesn't declare is a `500`, from core's `\LogicException`.
The target renders with the serializer of the pair's type, and the `view` check, the related
endpoint and the include walk all treat it as that type. Its resource needs no object-aware
`getType()`, and `jsonapi:optimize` doesn't ask for one, so one model can back several of the
types.
Writes are unchanged, so `fillUsing()` owns them, and the OpenAPI document is the same as for
any `MorphTo`. Core's [relations guide](https://github.com/haddowg/json-api/blob/main/docs/relations.md#identifying-the-target-without-loading-it)
covers the declaration.

### A `MorphToMany` stored as type and id rows

A parent whose members are join rows that each name a type and a key declares `identifiedBy()` on
the `MorphToMany` and returns its pairs in order:

```php
MorphToMany::make('companies', ['agencies', 'advertisers', 'publishers'])
    ->countable()
    ->identifiedBy(static fn(mixed $user): array => $user instanceof User
        ? $user->userCompanies->map(static fn(UserCompany $row): array => [$row->company_type, $row->company_id])->all()
        : [])
    ->fillUsing($writeTheJoinRows),
```

The linkage renders from the pairs in their order. A member type is scoped when a read of it may
leave out a row that exists: a global scope on its model, or a data provider of its own that may
hide rows. A `view` check doesn't count here, since it never filters a list.

- An unscoped type's pairs render with no query.
- A scoped type's ids are admitted whenever the linkage renders, in one key-only query per type
  for the whole page, and a hidden or missing member is left out of the linkage.
- `GET /users/{id}/companies` admits each scoped type over all of the parent's pairs, cuts the
  page from the admitted pairs, and only then loads the page's rows, one query per type. A page
  is never short and `?withCount=_self_` is exact. `?filter` and `?sort` work only over pivot
  fields, described below, and anything else is a `400`.
- `?withCount=companies` counts the admitted pairs.
- `?include=companies` loads the rows of its first page's members, one query per type, and
  leaves out a row that doesn't come back. A relation declared `withoutPagination()` loads every
  member's row.
- Wherever the linkage renders it is the first page the relationship endpoint serves, with that
  page's links.
- `GET /users/{id}/relationships/companies` pages the admitted pairs exactly as the related
  endpoint does, with the same paginator, `page`, `sort` and `filter` parameters and
  `?withCount=_self_`, but loads no rows. Other polymorphic to-many relationship endpoints still
  answer any query with a `400`.

The pairs must point at rows that exist. A scoped type checks every pair, so a pair whose row is
gone drops out and pages and totals stay exact. An unscoped type costs no query, so a dangling pair
of one still shows in the linkage, and a related page that reaches it comes back one member short.

Each member renders under its pair's type, so one model or record class can back several of the
types without an object-aware `getType()`, and `jsonapi:optimize` doesn't ask for one. A stored type the relation doesn't declare is a `500`. Writes go through `fillUsing()`, and
a replace keeps the members a scope hides. A provider that can admit ids without loading rows
implements `AdmitsIdsInterface`; the Eloquent and in-memory references do.

When a member type is served by its own scoping provider, the members are narrowed per member
type to the rows that provider admits, before the page is cut, so pages stay full and every
count matches. A write naming a member resolves it through its own member type's provider: a
hidden one is a `404`, and a replace keeps the hidden current members attached
([custom data providers](custom-data-providers.md#a-provider-that-scopes-its-rows)).

#### Pivot fields on the link rows

The rows can carry fields of their own. Declare the rows by their fields with `through()` and
`identifiedByRows()`, then declare the pivot fields with `fields()`, as on a `BelongsToMany`:

```php
MorphToMany::make('items', ['notes', 'photos'])
    ->storedAs('boardItems')
    ->through(BoardItem::class)
    ->identifiedByRows(owner: 'board', type: 'item_type', id: 'item_id')
    ->fields(Integer::make('position'), Str::make('label')->nullable())
    ->withFilters(Where::make('label', 'pivot.label'))
    ->defaultSort(new SortDirective(SortByField::make('position'), descending: false)),
```

`through()` names the row model, `owner` the `belongsTo` or `morphTo` on it that points at the
parent, or an attribute holding the parent's key, and `type` and `id` the attributes holding
each member's stored type and key. A `belongsTo` or an attribute identifies exactly one owning
type, so the rows of one table can't be shared by several owner types that way. A link table
several owner types share needs Eloquent's own `morphToMany` or `morphedByMany` instead.
`storedAs()` names the parent's relation core reads the rows from in memory. To read the rows
from the member's end, declare the relation back with
[`inverseOf()`](#listing-the-owners-of-link-rows-with-inverseof).

Each identifier renders its readable fields as `meta.pivot`, in the relationship document, in
the linkage of a resource document and on each resource of the related page. Both endpoints
take `sort` by any stored pivot field and `filter` by a `withFilters()` filter on a `pivot.`
column, and nothing else, since the members share no other field. With no `sort` the members
read in the relation's `defaultSort()`. Ties break by stored type, then id.

On Eloquent the endpoints query the rows in SQL from those fields alone: the rows of the
`through()` model owned by the parent whose type is a declared one, a scoped member type
narrowed in the same query to the keys its provider admits, then the filters, the sorts, the
tiebreak and the page, in one query. Narrowing goes through core's `LinkRowQuery::narrowed()`
on every path, linkage included: one key-only read of the rows for a whole page of parents,
then one admission per scoped type. The in-memory provider runs the same rules over the rows
core reads off the parent. A write keeps the members a scope hides, which core's write plan
receives.

Without `fillUsing()`, Laravel writes a declared relation's rows itself. A write's
`meta.pivot` is validated against the writable pivot fields, and core plans the write: the rows
to delete, the rows that move, the rows to update and the rows to insert. The Eloquent persister
first applies the plan to the parent's loaded rows: the dropped rows leave the relation, the kept
rows take their final positions and pivot values, and each new row of the `through()` model joins
it with its owner associated and its values in storage form. Nothing is saved yet, so a
before-update hook sees the new rows on the parent while the database, and each kept row's
`getOriginal()`, still hold the old ones. After the hooks, in the persister's `update()`, it runs
the passes in turn inside the write's transaction. On the relationship endpoint they run after
the changed parent's entity checks and the mutate policy, which see the new rows on the parent
and the old ones in the database. Every
other relationship write is held the same way ([lifecycle hooks](lifecycle-hooks.md#before-vs-after)).
The in-memory persister applies the plan to the rows held on the parent.

Declare `fillUsing()` beside `identifiedByRows()` when the application writes the rows its own
way and only wants the declared rows for reads, such as a `WhereMorph` filter run in SQL:

```php
MorphToMany::make('items', ['notes', 'photos'])
    ->storedAs('boardItems')
    ->through(BoardItem::class)
    ->identifiedByRows(owner: 'board', type: 'item_type', id: 'item_id')
    ->fillUsing(static function (Board $board, ToManyRelationship $linkage, array $data): Board {
        $board->syncItems($linkage, $data['mode'] ?? Mode::Replace);

        return $board;
    }),
```

The hook then writes the relation on every write path: the `data.relationships` of a create or
an update, the relationship endpoint's replace, add and remove, and each of those in an atomic
batch. Laravel never plans or writes the rows. Reads don't change: the linkage, `WhereMorph`,
the pivot sorts and filters, paging and the narrowing of a scoped member type still run over the
declared rows. Once the hook has run, each member's `meta.pivot` values and any positions are
written onto the rows it left, as for a relation declared with an `identifiedBy()` closure.

A relation declared with an `identifiedBy()` closure, for rows these fields can't describe, is
served in memory on every provider: each read loads all of a parent's rows through the closure.
`jsonapi:optimize` logs a notice for such a relation once it declares pivot fields, filters,
sorts, a default order or a count, or is paged. Its writes still go through `fillUsing()`, and
once the hook has run, each member's `meta.pivot` values are written onto its row: an Eloquent
row is saved, and any other row is set in place.

#### Listing the owners of link rows with `inverseOf()`

`inverseOf()` reads the rows of an `identifiedByRows()` relation from the other end: the
playlists that hold a track, where `items` lists what a playlist holds.

```php
// PlaylistResource
MorphToMany::make('items', ['tracks', 'episodes'])
    ->through(PlaylistItem::class)
    ->identifiedByRows(owner: 'playlist', type: 'item_type', id: 'item_id')
    ->fields(Integer::make('position'), DateTime::make('addedAt')->storedAs('added_at')->readOnly())
    ->positionedBy('position'),

// TrackResource
BelongsToMany::make('playlists', 'playlists')->inverseOf('items'),
```

`GET /tracks/7/playlists` and `GET /tracks/7/relationships/playlists` list those playlists. The
relation can be included, counted, paged by offset or cursor, queried with `relatedQuery` and
crossed by `WhereHas`, `WhereDoesntHave` and `->through()`. Each member carries the `meta.pivot`
that `/playlists/{id}/items` shows for the same row. Core's
[relations guide](https://github.com/haddowg/json-api/blob/main/docs/relations.md#listing-the-owners-of-link-rows-with-inverseof)
lists what the relation takes from `items`, which rows count and what is refused. In Laravel:

- **Model.** The `Track` model needs no method. One named `playlists()` is ignored. The row
  model's `owner` must be a `belongsTo`; an attribute holding the owner's key, or a `morphTo`,
  is enough for `items` but not for the inverse.
- **Scope.** The global scopes of the playlist model, soft deletes included, or the playlists'
  own provider narrow the members before the page is cut and the total counted. A playlist the
  caller can't see is missing from linkage, includes, counts and filter matches alike. Global
  scopes on the row model apply too.
- **Permission.** The track's gates and the playlists' `viewAny` apply, as for any to-many. A
  `security(read:)` on the inverse, or a `viewPlaylists` method on the track's policy, replaces
  `viewAny` and is checked against the track. When `items` has a read permission, by
  `security(read:)`, a `viewItems` method on the playlist's policy or a Gate ability of that
  name, boot and `jsonapi:optimize` fail until the inverse declares `security(read:)` itself. A
  `viewPlaylists` method alone doesn't satisfy that check, so name it with
  `->security(read: 'viewPlaylists')`.
- **Writes.** It is read-only. The relationship endpoint and an atomic operation answer `403`,
  and a create or update that sends it is handled as for any other read-only relation.
- **Loading.** The track never holds the members, so the relation renders links only until it is
  included or declared `withData()`.
- **Providers.** The provider of the owner type, `playlists` here, reads the rows. The in-memory
  provider scans the owners' rows, and answers a pivot filter or sort with a `400`.

[eloquent.md](eloquent.md#the-owners-of-link-rows-inverseof) has the queries.

**Or a native `morphToMany`.** A model can still declare `morphToMany()` and serve it as a plain
`BelongsToMany`. Prefer that when one link table is shared by several owner types, when clients
must write the relation from both ends, or when the forward side isn't declared with
`identifiedByRows()`. It repeats the table and columns on the model, matches the alias the morph
map gives and the key exactly as stored, and lists an owner once per row. Prefer `inverseOf()`
when `identifiedByRows()` already describes the rows and reading back is enough.

#### Members a closure queries with `queriedBy()`

When the members are computed, such as the values a setting may hold, and the application
already filters and pages them in SQL, declare `queriedBy()`. Its closure receives the parent,
core's `LinkRowQuery` and the request, and returns the page as a `CollectionResult` of
`IdentifiedMember` values.

> **Scoping is the closure's job.** The adapter doesn't narrow a queried relation by the
> scopes of its member types: no Eloquent global scope or scoping provider on a member type
> narrows its pages. A member the caller mustn't see still shows up if the closure returns
> it. The closure receives the request, so apply the caller's scope in its own query.

```php
MorphToMany::make('options', ['publishers', 'countries', 'categories'])
    ->countable()
    ->queriedBy(static fn(Target $target, LinkRowQuery $query, JsonApiRequestInterface $request): CollectionResult
        => $options->page($target, $query, Auth::user()))
    ->fields(Str::make('label')->readOnly())
    ->withFilters(Where::make('search'), Where::make('advertiser')->integer())
    ->withSorts(SortByField::make('label'))
    ->defaultSort(new SortDirective(SortByField::make('label'), false))
    ->withoutRelatedEndpoint(),
```

`GET /targets/{id}/relationships/options` hands the closure the request's filters and sorts,
every one the relation declares and none it doesn't, with the endpoint's page and whether
`?withCount=_self_` counts it, and renders the page it returns, each member's row as its
`meta.pivot`. Nothing loads all of a parent's members, and nothing narrows the query first, as
the warning above says. The closure breaks ties so pages don't overlap. The related endpoint, when it is exposed, pages through the closure the same way
and loads only that page's rows, one read per type. `?withCount=options` on a parent asks the
closure for a counted empty page.

A parent's document renders the relationship's links and meta only, never `data`, and the
closure doesn't run for it; `?include=options` is a `400`. Declare `withoutRelatedEndpoint()`
when the member types are related-only, so only the relationship endpoint is routed.

Writes go through `fillUsing()`. A write that needs the current members reads every one through
the closure, with no filters and no window: a replace that keeps the members a scope hides, a
write of pivot fields, and the relationship write's response, whose linkage echo lists every
member. Keep that cost in mind when a parent has many members.

The closure only ever receives an `OffsetWindow` or no window. A relation whose own paginator
pages by cursor fails as it builds, and `jsonapi:optimize` reports the same for a server
default that would, with `MorphToMany relation "options" declares queriedBy() and is paged by a
cursor paginator, but its closure only ever receives an offset window. Give the relation an
offset paginator with paginate(), such as PagePaginator or OffsetPaginator.` A relation declared
this way needs no relation method on its Eloquent model. `jsonapi:optimize` logs no in-memory notice for such a relation, and the
Eloquent and in-memory providers serve it alike, since neither queries it.
