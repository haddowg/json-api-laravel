# Lifecycle hooks

The hook trait is per-resource sugar over the [lifecycle events](lifecycle.md): implement
`ResourceLifecycleHooksInterface`, `use ResourceLifecycleHooksTrait`, and override just the
methods you need. The trait routes the dispatched events to your resource, so the logic lives
next to the fields it concerns — no listener wiring.

## Declaring hooks

```php
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\ResourceLifecycleHooksInterface;
use haddowg\JsonApiLaravel\Hook\ResourceLifecycleHooksTrait;

final class PlaylistResource extends AbstractResource implements ResourceLifecycleHooksInterface
{
    use ResourceLifecycleHooksTrait;

    public function beforeCreate(object $entity, HookContext $context): void
    {
        // derive a read-only slug + stamp an externalId before the persister flushes
        $title = Accessor::get($entity, 'title');
        Accessor::set($entity, 'slug', \Str::slug(\is_string($title) ? $title : ''));
    }

    public function beforeDelete(object $entity, HookContext $context): void
    {
        $tracks = Accessor::get($entity, 'tracks');
        if (\is_countable($tracks) && \count($tracks) > 0) {
            throw new ConflictHttpException('Cannot delete a playlist that still has tracks.');
        }
    }
}
```

Both are from the example's `playlists` — a mutating before-create hook and a before-delete
guard.

## The full hook set

| Hook | Signature | Return |
| --- | --- | --- |
| `beforeSave` | `(object $entity, bool $creating, HookContext $context)` | `void` |
| `afterSave` | `(object $entity, bool $creating, HookContext $context)` | `?DataResponse` |
| `beforeCreate` | `(object $entity, HookContext $context)` | `void` |
| `afterCreate` | `(object $entity, HookContext $context)` | `?DataResponse` |
| `beforeUpdate` | `(object $entity, object $original, HookContext $context)` | `void` |
| `afterUpdate` | `(object $entity, HookContext $context)` | `?DataResponse` |
| `beforeDelete` | `(object $entity, HookContext $context)` | `void` |
| `afterDelete` | `(object $entity, HookContext $context)` | `DataResponse\|MetaResponse\|NoContentResponse\|null` |
| `beforeRelationshipMutate` | `(object $parent, HookContext $context)` | `void` |
| `afterRelationshipMutate` | `(object $parent, HookContext $context)` | `?IdentifierResponse` |
| `afterFetchOne` | `(object $entity, HookContext $context)` | `?DataResponse` |
| `afterFetchCollection` | `(array $items, HookContext $context)` | `?DataResponse` |

`ResourceLifecycleHooksTrait` gives every method a no-op default, so you override only what
you need.

## Before vs after

- **A before hook** runs before persistence, inside the
  [write's transaction](lifecycle.md#the-writes-transaction), and only for a caller the
  [policy checks](authorization.md#policies-run-before-hooks-and-events) let through. Mutating the entity there is
  durable (the example derives `slug`/`externalId` in `beforeCreate`), and so is a row it
  saves, unless a later step throws. **Throwing aborts** the operation, rolls back what the
  hook and the earlier hooks wrote, and renders through the [error pipeline](errors.md), the
  clean way to veto a write (`beforeDelete` throwing a `409`). A hook that has to record the
  rejection makes the record outside the transaction (see
  [lifecycle](lifecycle.md#the-writes-transaction)). A hook that opens its own transaction on the
  `DB` connection needs nothing more; one that calls `beginTransaction()` on the persister
  instance itself must close it, because the persister can't tell that level from the
  write's own. Work that must wait for the commit, such as queueing a job, goes to the
  [`AfterCommit`](lifecycle.md#running-code-after-the-commit) service, which the resource
  can take in its constructor.
- **Hooks run before any relationship write reaches the database.** An update applies the
  relationships in its body to the models before `beforeSave` and `beforeUpdate` run: the
  parent holds each to-many's new members as its loaded relation, the members take their new
  foreign keys and positions, and a declared `MorphToMany`'s link rows and a fill hook's rows
  take their final positions and pivot values. Nothing is saved until the persister's
  `update()`, after the hooks, which runs the held writes in order inside the write's
  transaction: a join's sync, attach and detach, the foreign keys on related rows (another
  type's persister's included), and positions in the passes that keep a unique index. A query
  the hook runs reads the relationships as they were, and each changed row's `getOriginal()`
  holds its stored values. A refusal storage raises, such as `REMOVAL_PROHIBITED` for a row
  whose foreign key can't be cleared, now comes after the hooks, with the same document. Inside
  an [atomic batch](atomic-operations.md) each operation writes before the next starts. On the
  relationship endpoint the writes run after the entity checks and the mutate policy. A hook
  that saves a related row itself writes it then, outside the passes that keep a unique
  position index. Entity constraints and policies run before the write as well: one that
  reads the model's loaded relation sees the new members, but one that queries storage, such
  as `$user->companies()->count()`, reads the relationships as they were. A rule that needs the
  stored result belongs in a [before-commit check](#validating-before-the-commit).
- **After hooks and the response** come after the commit, so a failure while serializing the
  response returns an error with the write already stored.
- **An after hook** runs after the operation and, by returning a response value object, **may
  replace the response** — reshape the rendered document, or return a `204` from
  `afterDelete`. Returning `null` keeps the default response. A replacement `DataResponse`
  that renders other resources has their relations loaded through their providers as a
  read would, so its linkage and `included` are scoped the same.
  `afterDelete` may also answer a meta-only `MetaResponse`, which is filled with the
  [delete's typed meta](openapi.md#typed-document-meta).

## `HookContext`

Every hook receives a `HookContext` carrying the operation's request, server name, and type —
the same context the events expose, so a hook can branch on the request (e.g. an authed-only
side effect). It is a readonly value object with public properties, not getters:
`$context->request`, `$context->serverName`, `$context->type`, and for the relationship
hooks `$context->relation`, `$context->linkage` and `$context->mode`. A before hook can also queue an
entity it changed itself with `$context->validateBeforeCommit($entity)`, so its resource's
[before-commit check](#validating-before-the-commit) runs on it. Calling it from an after hook,
once the write has committed, throws a `LogicException`. A `HookContext` you build yourself
queues nothing. `$context->request`,
like an event's `request`, is the request as the client sent it, a whole number sent as
`5.0` included. The typed, normalised values are on the hydrated model, in the values a
field's `fillUsing()` or `deserializeUsing()` hook receives, and in an action's
`requestMeta()`.

`$context->writtenMeta()`, and `writtenMeta()` on the write events a listener receives, return
the typed `meta` the write sent: `->document` for its top-level `meta` and `->resource` for its
`data.meta`, each validated against what the type declares in `requestDocumentMeta()` and
`resourceMeta()` (see [typed request meta](openapi.md#typed-request-and-resource-object-meta)).
They are empty for a write that sent none. `->document` is also empty when the type declares no
request meta for the write, as an action's `requestMeta()` is, and `->resource` is empty when
the type declares no `resourceMeta()` for it. The raw `meta` and `data.meta` stay readable on
`$context->request`.

## Validating before the commit

Some rules only hold once a request has finished writing. "A ledger with entries has exactly
one default entry" is false halfway through an [Atomic Operations](atomic-operations.md) batch
that adds the ledger's entries one operation at a time, and a `beforeSave` hook on the ledger
never sees the entries anyway. Implement `ValidatesBeforeCommitInterface` on the resource and
the package runs your check after the request's last write, inside its transaction, before it
commits:

```php
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiLaravel\Validation\ValidationFailed;

final class LedgerResource extends AbstractResource implements ValidatesBeforeCommitInterface
{
    public function validateBeforeCommit(object $entity, HookContext $context): void
    {
        $defaults = $entity->entries()->where('kind', 'default')->count();
        if ($entity->entries()->exists() && $defaults !== 1) {
            throw new ValidationFailed([new Error(
                status: '422',
                code: 'VALIDATION_FAILED',
                title: 'Unprocessable Entity',
                detail: 'A ledger with entries has exactly one default entry.',
                source: ErrorSource::fromPointer('/data/relationships/entries'),
            )]);
        }
    }
}
```

Throwing any `JsonApiExceptionInterface` fails the request and rolls back everything it wrote.
Write pointers relative to the entity's own resource document, such as
`/data/attributes/name` or `/data/relationships/entries`. Every check runs even after one
fails, and the client gets every failure in one `BeforeCommitValidationFailed` document. Each
error gains `meta.resource`, naming the resource as `{type, id}`, or as `{type, lid}` for one a
batch created under a `lid`. A pointer is kept only when the entity is the resource a create or
update sent. Any other entity's error has its pointer dropped, since the request sent no
document for it. That includes the parent of a relationship-endpoint write, whose request body
is linkage, and anything an action changed. Inside a batch the error points into the operation
that created or last updated the resource, or at the first operation that named it. An entity
a check queues while the checks run was named by no operation, so its error has no pointer.
See [atomic operations](atomic-operations.md#checks-before-the-commit).

The check runs for:

- every entity of the type that the request created, updated or wrote a relationship of;
- every parent a `NamesParentsToValidateInterface` resource names, for the entities the request
  wrote and for the members a to-many write added or removed;
- every entity queued with `$context->validateBeforeCommit($entity)` from a before hook, or
  with [the action context's](actions.md#validating-before-the-commit) `validateBeforeCommit()`.

An entity the request deleted is never checked. Each entity is checked once, in the order it
first came up, however many operations touched it. Eloquent keeps no identity map, so two model
instances of one row, with the same connection, table and key, count as one entity, and the
check receives the most recent instance the request handled. Query relations in the check, as
the example does, rather than reading relations an earlier operation may have loaded.

The check validates only. A change it makes to the entity is not saved. A throwable that isn't a
`JsonApiExceptionInterface` rolls the request back and answers `500`, as it does from any other
hook.

A child resource names the parents whose rules it can break by implementing
`NamesParentsToValidateInterface`:

```php
use haddowg\JsonApiLaravel\Hook\NamesParentsToValidateInterface;

final class EntryResource extends AbstractResource implements NamesParentsToValidateInterface
{
    public function parentsToValidate(object $entity, HookContext $context): iterable
    {
        $ledger = $entity->ledger()->first();

        return $ledger === null ? [] : [$ledger];
    }
}
```

`parentsToValidate()` is called for an entry the request creates, updates, deletes or writes a
relationship of. An update or relationship write calls it on the entry as it was before the
change and as it is after, so an entry moved from one ledger to another checks both. On an
update the "before" entry is the same snapshot `beforeUpdate()` receives as `$original`. A
delete calls it before the entry is deleted. Reading the parent with a query, as above, makes
the snapshot read its own foreign key.

A write of a ledger's own to-many `entries` calls it too, on each entry the write actually adds
or removes, before and after the change. That covers the relationship endpoint, an Atomic
Operations relationship operation, and `entries` sent in a create or update body. Moving an
entry into ledger A through A's `entries` therefore checks the ledger it left as well as A.
Members the write leaves where they were aren't read. The parents come up in this order: those
named before the change, then the written entity, then those named after it.

`validateBeforeCommit()` is sugar over the `BeforeCommitEvent`
(`haddowg\JsonApiLaravel\Event\BeforeCommitEvent`, with `type`, `entity` and `context`). It is
dispatched once for each entity above: a written entity of a type that implements the
interface, and a named or queued entity whatever its type, so a listener can check a parent
whose resource doesn't implement it. A request that writes only types implementing neither
interface, and queues nothing, dispatches none. A type whose resource implements either interface needs a
persister that implements `TransactionalDataPersisterInterface`, since a failed check has to
roll the write back. Writing one through a persister that can't transact throws a
`LogicException` naming the type, before anything is written. A write with no transaction that
still leaves an entity to check, such as a `GET` action queueing one, throws a `LogicException`
naming its type when the checks would run.

A type is resolved from the entity's class when a hook names or queues it: the types the
declared type-to-model map gives the nearest class, starting from the entity's own and walking
up its parents. A type with no declared model, such as an in-memory one, maps to the class its
persister instantiates. When several types match, each resource's `getType()` decides, as it does for a polymorphic relation, and a class that still maps to more
than one type throws a `LogicException` naming it.

## Hooks vs events vs model events

- **Hooks** — logic that belongs to one resource; the ergonomic default.
- **[Events](lifecycle.md)** — cross-cutting concerns across many types (audit, metrics),
  queued work, or `Event::fake()` in tests. The workbench's
  [`AuditLogSubscriber`](https://github.com/haddowg/json-api-laravel/blob/main/workbench/app/MusicCatalog/Listeners/AuditLogSubscriber.php)
  is the worked example — an audit trail plus a read-only gate from one subscriber.
- **[Eloquent model events](eloquent.md#eloquent-model-events-still-fire)** — persistence
  concerns that must fire on any write path, not just API-driven ones.
