# Validation

Validation is **always on**. Unlike the Symfony bundle (where the validator bridge is an
opt-in `suggest`), `illuminate/validation` ships with Laravel, so this package translates
core's declared constraint vocabulary into **real Laravel rules with real, localizable
messages** on every write — no configuration (see
[authorization](authorization.md) for how validation and the policy checks are ordered).
Core declares the constraints on the fields; this package executes them.

## How it works

A field's constraints (declared with the fluent methods or `constrain()`) become Laravel
rules; the document is validated **before hydration**, create-vs-update aware. A violation
renders as a `422` with a JSON:API `source.pointer` derived from the dot path:

```php
Str::make('title')->required()->maxLength(200);
Email::make('email')->required()->strict();
Str::make('password')->writeOnly()->minLength(8)->requiredOnCreate();
```

```json
{ "errors": [ {
  "status": "422",
  "source": { "pointer": "/data/attributes/title" },
  "detail": "The title field is required."
} ] }
```

Messages come from Laravel's translator (the `validation` language files), so they localise
for free and you override them the usual Laravel way.

Every `DateTime`, `Date` and `Time` field also gets a rule that accepts a string only in the
shape the field documents, the same check core's cast makes. A `date-time` field takes an
RFC 3339 date-time with an offset, so `last year` or `2026-11-05 09:42` is a `422` at the
attribute, on a field with a `fillUsing()` hook too. It is answered as any malformed
attribute value is, a `422` `VALIDATION_FAILED`. A field whose format no keyword names takes
exactly what that format writes, so a `Time` with its `H:i:s` default takes `09:42:00` and
refuses `09:42`. A date bound is not checked against a value that rule refuses.

That error's `detail` is core's message for the field's kind of date, the same in the
Symfony bundle and on a date filter, and its `source.pointer` says which attribute it was:
`This value is not an RFC 3339 date-time with an offset, such as 2026-10-01T00:00:00Z.`,
`This value is not a date like 2026-10-01.` or `This value is not a time like 09:42:00Z.`,
showing the field's declared `->example()` or a fixed one. It does not come from Laravel's
`validation` lines; translate it under its own key in the `jsonapi-errors` group, see
[date messages](errors.md#date-messages).

## The constraint → rule map

Core's constraint VOs translate to the natural Laravel rule:

| Core constraint | Laravel rule |
| --- | --- |
| `required()` / `requiredOnCreate()` | `required` (create/update-context aware) |
| `nullable()` | `nullable` |
| `minLength()` / `maxLength()` | `min:` / `max:` (string length) |
| `min()` / `max()` (numeric) | `min:` / `max:` |
| `Pattern` / `SlugFormat` | `regex:~…~Du`, so `$` refuses a trailing newline and `.` counts characters, as ECMA-262 does |
| `In` | `Rule::in(...)` |
| `enum(BackedEnum::class)` | `Rule::enum(...)` |
| `After` / `Before` / date bounds | closure rules coercing to `DateTimeImmutable` |
| `Sequentially` | `bail` (stop on first failure) |
| `When` | `Validator::sometimes(...)` (conditional re-validation) |
| `CompareField` | `gte:`/`lte:` or closures against the sibling value |
| `AtLeastOneOf` | a composite closure |
| `Each` (list items) | array-element rules |
| `Map` children | nested dot-notation rules → `/data/attributes/<map>/<child>` pointers |
| `Obj` children | the same dot-notation cascade as `Map` (one value, one json column) |
| `OneOf` variants | the discriminator selects the variant; its children cascade like `Map`'s, an unknown discriminator is a `422` at `/data/attributes/<field>/<discriminator>` |
| `Union` members | the value's JSON type selects the member; its rules apply at the union's pointer, a list member's element rules at `/data/attributes/<union>/<index>`; see [unions](composite-attributes.md#unions) |
| `ArrayList` of `Obj` / `OneOf` | each element validates as its `Obj` or `OneOf` would, at `/data/attributes/<list>/<index>/…`; see [lists of structured elements](composite-attributes.md#lists-of-structured-elements) |
| `Shape` | not translated — value-validated by core's opis `SchemaValueValidator` when opis is installed (see [composite attributes](composite-attributes.md)) |

A required field must be present on create and may be left out of an update. When it is
sent, Laravel's `required` applies: a string can't be empty or whitespace-only, and a list,
a map or a field type of your own can't be empty. A boolean, a number, a `OneOf` and a
`Union` only have to be non-null, so `false` and `0` are valid. An empty object for a required `OneOf` selects no variant, so
it gets that error rather than `required`. A required union's string or list member still
refuses an empty value. A field that is both required and nullable also accepts an explicit
`null`, on create and on update, and still rejects a blank value.

### Stored values on an update

A `PATCH` sends only the attributes it changes, so the validator merges the stored
attributes under the request's and validates the result. A `compareWith()` then compares
against a sibling the request left out, and a stored `null` is dropped before the merge.

A rule declared for updates only, inside `onUpdate()` or with `requiredOnUpdate()`, is the
exception. It narrows what an update may send, and the stored value may sit outside it: a
create, a hook or the server wrote it. So it judges a member only when the request sends
that member:

```php
Str::make('state')->enum(TaskState::class)
    ->onUpdate(fn (StrBuilder $field) => $field->in([TaskState::Cancelled, TaskState::Queued]))

// stored state: completed
// PATCH /tasks/1 with only `label`           → 200, state stays completed
// PATCH /tasks/1 with state: "completed"     → 422 at /data/attributes/state
```

The same holds for a member of a nested object, a union variant's member, a `Shape` and a
pivot field of a member already in the relationship. Two kinds of update-only rule still
read stored values. A `compareWith()` runs when the request sends either of its two
fields, and compares against the stored value of the other. A `when()` always runs,
because its condition receives the request and can depend on any part of it. Rules that
apply to creates and updates alike see the stored value of an omitted member.

### A value of the wrong JSON type

Laravel's `boolean`, `integer` and `numeric` rules accept strings such as `"1"`, so they
can't hold a value to the JSON type the write schema documents. Core's
`ValueTypes::mismatchesIn()` does that instead: a string for `Str` and the date fields, a
boolean for `Boolean`, an integer for `Integer`, a number for `Decimal`, a list for
`ArrayList` and an object for `Obj`, `OneOf`, `Map` and `ArrayHash`, at any depth. Each
value without its type is the only error at its pointer, worded by Laravel's own message
for the type, such as `The options.notify publishers field must be true or false.` or
`The rows.0.key field must be a string.`. An object uses the `array` message and a list
the `list` message. Laravel has no message for a value of several types, so a union names
them all: `The value field must be a string, a number, a boolean or a list.` An explicit `null` on a field that is not nullable keeps the first
error Laravel's rules gave it. A pivot field's value in a linkage member's `meta` is
checked the same way.

### Empty and whitespace-only strings

Laravel skips every rule except `required` and its relatives for an empty or
whitespace-only string. The package adds a check to each constraint that can reject one, so
those strings get the same outcome as in the Symfony bundle, wherever the constraint is
declared: on the attribute, on an `Each` item, inside `Sequentially`, `AtLeastOneOf` or
`when()`, or on a `Map`, `Obj` or `OneOf` child. The string isn't trimmed first.

- `minLength(1)` rejects `""` but accepts `"   "`, which is three characters long.
  `maxLength` measures the same way.
- A pattern or format (`email`, `url`, `uuid`, `ulid`, `ip`, `slug`) accepts `""` and
  checks `"   "` like any other value, so `"   "` fails all of them.
- `in` and `notIn` check whether `""` or `"   "` is in the list.
- `min`, `exclusiveMin` and `multipleOf` reject a blank string as not numeric, and the
  item and property counts reject it as not an array. `max` and `exclusiveMax` accept it,
  as they do in the bundle.

An `Each` item that fails points at the item itself, for example `/data/attributes/tags/0`.
Rules you pass through `LaravelRules` or a custom translator keep Laravel's own handling.

### UUIDs

`uuid()` takes a hyphenated UUID with a version from 1 to 8 and the RFC variant (`8`, `9`,
`a` or `b` starting the fourth group), in either case, as the Symfony bundle's strict check
does. `uuid($version)` takes only that version. Laravel's own `uuid` rule is looser: it
accepts any hex in that shape, the nil UUID `00000000-0000-0000-0000-000000000000`
included, and the package refuses those.

The example's `users.passwordConfirm` composes three of these (an `AtLeastOneOf`, a
conditional `When`, and an equality `CompareField`).

## Unique values: `Rule::unique` pre-hydration

Core's `UniqueEntity` maps to Laravel's `Rule::unique` and runs **before hydration** — a
better fit than the bundle's post-hydration seam, because the DB-level rule joins the same
validation pass:

```php
use haddowg\JsonApiLaravel\Validation\Constraint\UniqueEntity;

Email::make('email')->required()->strict()->constrain(new UniqueEntity(['email']));
```

A duplicate is a `422` at `/data/attributes/email`, caught against the table before any write.
That check covers the whole table: a row the caller can't see still counts.

### Unique among the rows the caller can see

`scoped: true` compares only against the rows the caller can read, so one tenant's slug
doesn't block another's:

```php
Str::make('slug')->constrain(new UniqueEntity(['slug'], scoped: true));
```

The rows that count are the ones the type's own endpoint would return: the model's global
scopes apply, and a type served by a
[provider that scopes its rows](custom-data-providers.md#a-provider-that-scopes-its-rows)
counts only the rows that provider returns. A type with no Eloquent model is checked by
reading its provider. On update the row being updated never counts, so a `PATCH` that leaves
the value alone passes.

More options, each mirroring the Symfony bundle's `UniqueEntity`:

| Option | Effect |
| --- | --- |
| `using` | narrows the query: a local scope name such as `'active'`, or `fn (Builder $query) => …` |
| `errorPath` | the attribute the `422` points at, such as the second field of a composite key |
| `ignoreNull` | `true` by default: a null value skips the check; `false` treats null as a value |
| `model` | compares against another model's table |

```php
Str::make('code')->constrain(new UniqueEntity(['code', 'region'], using: 'active', errorPath: 'region', ignoreNull: false));
```

Setting any of these runs the check against the stored rows instead of `Rule::unique`.

## Entity-level (post-hydration) validation {#entity-level-validation}

For a check that needs the assembled entity (or that must run after hydration), the
post-hydration seam still exists — the Laravel twin of the bundle's `EntityConstraintInterface`.
Use it for domain invariants that a field-level rule cannot express.

Implement `EntityConstraintInterface` on a constraint value object, attach it to a field
with `constrain()`, and register a translator whose rule receives the hydrated entity as its
value. A violation of a constraint on an attribute points at `/data/attributes/<name>`, one
on a relation at `/data/relationships/<name>`:

```php
// IntegrationUserResource::fields()
BelongsToMany::make('companies', 'companies')->constrain(new AtLeastOneCompany()),

// the translator's rule
public function validate(string $attribute, mixed $value, \Closure $fail): void
{
    if ($value instanceof IntegrationUser && $value->companies()->count() === 0) {
        $fail('An integration user needs at least one company.');
    }
}
```

### After a relationship write

The relationship endpoints run the entity pass too. A `PATCH`, `POST` or `DELETE` on
`/{type}/{id}/relationships/{name}`, and an atomic `add`, `update` or `remove` whose `ref`
names a relationship, applies the change inside the persister's transaction and then
validates the changed entity, in the update context, before it commits. A violation is a
`422` with the same pointer an update would give, and nothing is saved. Removing the last
company above is a `422` at `/data/relationships/companies`, and the company stays. Inside
an atomic batch the pointer gains the operation's prefix, such as
`/atomic:operations/2/data/relationships/companies`, and the whole batch rolls back.

Read the relation's current state through the query builder, `$value->companies()`, or the
in-memory object's property. A relation loaded on the model before the write can be stale.

Only the entity pass runs. The attribute rules are not checked again, so a stored value
that a newer attribute rule would refuse doesn't block a relationship write. `UniqueEntity`
is a pre-hydration rule, so it doesn't run here either, and a constraint limited to create
doesn't run. A resource whose stored data already breaks one of its entity-level
constraints gets that `422` on every relationship write until the data is fixed.

## Required relationships

A relation declared `required()`, `requiredOnCreate()` or `requiredOnUpdate()` is held to the
same rule as a required attribute, before hydration and before any write hook runs. A create
must send it, so leaving it out of `data.relationships`, or sending no `relationships` member at
all, is a `422` at `/data/relationships/<rel>` with the `required` rule's message. A write that
does send it may not send it empty, on a create or on an update where it is required: a `null`
to-one or an empty to-many is the same message at `/data/relationships/<rel>/data`. An update
may still leave it out.

```php
BelongsTo::make('owner', 'members')->required(),
BelongsToMany::make('watchers', 'members')->requiredOnCreate(),

// POST /tasks with no `owner`                    → 422 at /data/relationships/owner
// POST /tasks with "watchers": {"data": []}       → 422 at /data/relationships/watchers/data
// PATCH /tasks/1 with "owner": {"data": null}     → 422 at /data/relationships/owner/data
// PATCH /tasks/1/relationships/owner, "data": null → 422 at /data
//   "The owner field is required."
```

A full replacement through `PATCH …/relationships/{rel}` is an update, so a relation required
on update can't be emptied there either. Adding `nullable()` lets a required to-one be sent as
`null`; it still has to be sent on a create. A required to-many that also declares
`minItems(1)` reports an empty set once, with the bound's message. A relation read-only for the
caller isn't checked. Atomic operations and custom actions taking a resource document run the
same check, the atomic pointer carrying the operation's prefix.

## To-many member counts

A to-many relation's `minItems()` and `maxItems()` bound how many members a write may set.
The validator checks them whenever a write supplies the whole member set:

| Write | Pointer |
| --- | --- |
| a to-many in a create or update's `data.relationships` | `/data/relationships/<rel>/data` |
| a `PATCH …/relationships/{rel}` full replacement | `/data` |

Atomic operations run the same checks, with the operation's prefix on the pointer
(`/atomic:operations/<n>/data/relationships/<rel>/data` or `/atomic:operations/<n>/data`).
Each broken bound is one `422` carrying the `min:` or `max:` message a list attribute's
`minItems()` or `maxItems()` gives:

```php
BelongsToMany::make('players', 'players')->minItems(1)->maxItems(2),

// PATCH /squads/1/relationships/players with "data": []
// → 422 VALIDATION_FAILED at /data:
//   "The players field must have at least 1 items."
```

A repeated member counts once, because the write stores a deduplicated set. A `POST` or
`DELETE` on `…/relationships/{rel}` adds or removes members rather than setting them, so the
bounds don't apply there; declare an entity-level constraint
([after a relationship write](#after-a-relationship-write)) when the resulting set must stay
in range. A create that leaves the relationship out isn't checked either, and neither is a
relation that is read-only for the caller.

## Filter-value validation

Filter values are validated too: a `filter[releasedAt][min]=banana` is a clean `400`, not a
database error. Declared filters carry their expected type (`->integer()`, `->boolean()`,
date-aware filters), and a value that fails coercion is rejected before it reaches the query.
Each bad `DateRange` bound is one error with core's date message, such as `This value is not
an RFC 3339 date-time with an offset, such as 2026-10-01T00:00:00Z.` A `Where` comparing with
an equality or ordering operator, a `WhereIn` and a `WhereNotIn` over a `DateTime`, `Date` or
`Time` field, of the type or reached with `->through()`, read each value or member as that
field's date when they declare no rules of their own, so a malformed one is a `400` with the
same message, one error per value.
A [list filter](eloquent.md#list-filters) validates each member on its own, and rejects a value
that isn't a list it accepts. A [filter family](eloquent.md#filter-families) key is validated by
the rules of the filter it resolves to.

## Custom constraints

Register a class-keyed translator for your own `ConstraintInterface` value objects — the
extension point. It is consulted after the built-in vocabulary, first
`supports()` match wins:

```php
use haddowg\JsonApiLaravel\Facades\JsonApi;

JsonApi::constraintTranslator(\App\JsonApi\Validation\MyConstraintTranslator::class);
```

When a constraint has no natural Laravel rule, ship it as an invokable
`ValidationRule` and translate to that.

A constraint that neither the built-in vocabulary nor a registered translator handles
throws a `LogicException` naming its class. The one exception is a composite you author
on core's
[`ProvidesJsonSchema`](https://github.com/haddowg/json-api/blob/main/docs/constraints.md#rolling-your-own-composite-constraint),
whose `contribute()` adds a `oneOf`, `anyOf` or `allOf`: with no translator it documents
its shape in the OpenAPI document and validates nothing. For a value-validated composite,
use the built-in [`Shape`](composite-attributes.md).

### Native Laravel rules without a translator: `LaravelRules`

For a one-off Laravel-native rule, skip the bespoke VO + translator and wrap the raw
`illuminate/validation` rules in
[`LaravelRules`](../src/Validation/Constraint/LaravelRules.php), attached with
`constrain()`:

```php
Str::make('slug')->constrain(LaravelRules::make(['alpha_dash', 'min:3']));
```

The translator recognises the carrier and passes the wrapped rules straight to the
validator — so they run in the same `422` pass (and, because the filter-value validator
shares the translator, on `filter[…]` values too) with nothing to register. A rule can be
a string (`'min:3'`), a `Rule` builder (`Password::defaults()`), or an invokable
`ValidationRule`. Scope it with `->onCreate()` / `->onUpdate()`.

A native rule is **invisible to the generated OpenAPI/JSON Schema** by default (it
validates but doesn't document). Declare the value schema it implies with `->schema()` — a
closure over core's neutral `Schema` VO (it rides core's
[`ProvidesJsonSchema`](https://github.com/haddowg/json-api/blob/main/src/Resource/Constraint/ProvidesJsonSchema.php)
seam) — when you want it in the document:

```php
Str::make('slug')->constrain(
    LaravelRules::make(['alpha_dash', 'min:3'])
        ->schema(static fn(Schema $s): Schema => $s->withMinLength(3)),
);
```

Keep the fragment framework-neutral so the byte-compatible twin (the Symfony
`NativeConstraints` carrier) emits the identical schema. `LaravelRules` couples the field
to Laravel, so prefer a core constraint when one exists and reach here only for a genuinely
native rule.

## Non-goal: FormRequest integration

This package deliberately does **not** integrate Laravel `FormRequest` classes — they are a
competing validation source that would fight the document-first bridge. Declare your rules on
the resource fields (and the post-hydration seam); that is the single source of truth. The
optional opis JSON-Schema linter (`opis/json-schema`) is a separate, structural document check
— see [multi-server-and-testing](multi-server-and-testing.md#schema-conformance).
