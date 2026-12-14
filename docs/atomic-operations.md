# Atomic operations

The package supports the JSON:API **Atomic Operations** extension: a batch of create / update
/ delete / relationship operations submitted to one endpoint and applied in a single database
transaction — all succeed or all roll back.

## Enabling it

It is opt-in. Turn it on in `config/jsonapi.php`:

```php
'atomic_operations' => [
    'enabled' => true,
    'path'    => '/operations',
],
```

That registers `POST /operations` (per server, under the server prefix). The example enables
it at `/operations`.

A batch only reaches the types of the server it is posted to. An operation on a type that server
does not serve, by `ref`, `href` or `data.type`, refuses the whole batch with a `404`
(`ATOMIC_TARGET_TYPE_UNKNOWN`), the same as a direct request to a route the server doesn't have.

## The request

Send the atomic media type and an `atomic:operations` array:

```http
POST /api/operations
Content-Type: application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"
Accept:       application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"

{
  "atomic:operations": [
    { "op": "add",    "data": { "type": "artists", "attributes": { "name": "Boards of Canada" } } },
    { "op": "add",    "data": { "type": "albums",  "attributes": { "title": "Music Has the Right to Children" },
                                "relationships": { "artist": { "data": { "type": "artists", "lid": "a1" } } } } },
    { "op": "update", "ref": { "type": "albums", "id": "1" }, "data": { "type": "albums", "id": "1", "attributes": { "explicit": true } } },
    { "op": "remove", "ref": { "type": "albums", "id": "2" } }
  ]
}
```

An operation can name its target by `href` instead of `ref`. An `href` names one target, so
the package checks every `href` before it writes anything. An `add` takes a collection URL, an
`update` or `remove` takes a single resource URL, and any op can take a `/relationships/` URL.
Any other `href` refuses the whole batch with a `400` pointed at that operation's `href` member.
This covers an `href` with a query string or fragment, a related-resource URL, a custom action
URL, and a collection URL on an `update` or `remove`, so `remove` at `/api/albums?filter[...]`
can't delete a filtered set. These answer `ATOMIC_HREF_INVALID`. An `href` that matches no
JSON:API route answers `ATOMIC_HREF_UNRESOLVABLE`.

A [singleton](resources.md#singleton-types) can be targeted either way. A `ref` names it by
`{type, id}` as any other resource. An `href` of `/api/inbox`, or a relationship URL under it,
resolves the caller's id as a direct request does, before anything is written: a caller with
no inbox refuses the batch with a `404`, and an `add` at `/api/inbox` is an
`ATOMIC_HREF_INVALID`, since a singleton has no collection to add to.

## Local ids (`lid`)

A `lid` (local id) lets one operation reference a resource created earlier **in the same
batch**: the first `add` mints an artist under `lid: "a1"`; the second references it as its
`artist` relationship. The package's lid registry resolves the reference once the referent is
persisted, so the whole graph is created in one transaction. An `update` of a resource
created earlier names it by the same `lid`, in its `ref` and in its resource object, which
must carry an `id` or a `lid` as every update body does.

## The transaction and deferred work

The batch runs inside `DB::transaction`. A write outside a batch runs in a transaction of its
own (see [lifecycle](lifecycle.md#the-writes-transaction)); inside one, each operation runs in
the batch's. **After\*** JSON:API events/hooks are **deferred to
after commit** — so a post-commit side effect never fires for an operation that a later
failure rolls back. Callbacks an operation adds to
[`AfterCommit`](lifecycle.md#running-code-after-the-commit) wait for the batch in the same
way: they run once the whole batch commits, in the order the operations added them and before
the deferred After\* events, and a rollback drops every one of them. A batch sent from inside
a transaction the application opened holds them until the application commits. Note the split:

> [!NOTE]
> **Eloquent model events fire mid-transaction** (on each `$model->save()`), while the
> package's After\* events/hooks defer to after the batch commits. If a side effect must not
> run on a rolled-back operation, put it in an After\* [hook](lifecycle-hooks.md) or an
> `AfterCommit` callback, not a model observer. See [eloquent](eloquent.md#eloquent-model-events-still-fire).

## Checks before the commit

A resource implementing `ValidatesBeforeCommitInterface` is checked once every operation has
applied and before the batch commits, so a rule that spans several operations sees the batch's
complete state (see [lifecycle hooks](lifecycle-hooks.md#validating-before-the-commit)). The
batch checks every entity its operations wrote, the parents they named and the entities their
hooks queued, each once, and skips any the batch deleted. A failed check rolls the whole batch
back, and the response carries every failure:

```json
{
  "errors": [
    {
      "meta": {"resource": {"type": "ledgers", "lid": "new"}},
      "status": "422",
      "code": "VALIDATION_FAILED",
      "title": "Unprocessable Entity",
      "detail": "A ledger with entries has exactly one default entry.",
      "source": {"pointer": "/atomic:operations/0/data/relationships/entries"}
    }
  ]
}
```

Each error points into the operation that created or last updated the resource, a
relationship operation on it included, with the check's own pointer below it. A resource no
operation wrote, such as a parent an entry named, points at the first operation that named it,
as `/atomic:operations/2` with nothing below, because that operation's document isn't the
resource's. `meta.resource` names the resource by its `lid` when an operation of the batch
created it with one, and by its `id` otherwise. An entity a check queues while the checks run
was named by no operation, so its error carries `meta.resource` and no pointer. Errors come in
the order their entities came up: a moved entry's former ledger, then the ledger the operation
wrote, then the entry's new ledger.

## OAuth scopes

With [scope enforcement](scopes.md) on, the batch needs the endpoint's own scopes,
`jsonapi.atomic_operations.scopes`, and every operation in it is checked against the scopes
the equivalent request would need, before the transaction opens. The first operation that
fails refuses the whole batch with a `403 INSUFFICIENT_SCOPE` pointing at
`/atomic:operations/<index>`, and nothing is written. A create or update carrying
`relationships` needs only its own scopes.

## Types a batch can't write

Every type a batch writes needs a persister that implements
`TransactionalDataPersisterInterface`, as the Eloquent persister does. A batch naming a type
whose persister doesn't, in an operation's `ref`, `href` or resource object, is refused up front
with a `403` `ATOMIC_OPERATIONS_NOT_SUPPORTED`, before any write. A type with no registered
persister at all gets a `404` `ATOMIC_TARGET_TYPE_UNKNOWN` instead.

A type can stay out of batches on purpose too, for a write that has to run in a request of its
own, for example because it calls an outside service that can't be rolled back. Declare it
`#[AsJsonApiResource(atomic: false)]`. It keeps its own endpoints, and a batch naming it gets
the same `403`. A batch may still link to either kind of type from another type's
relationships, because that writes nothing of the linked type.

`atomic: false` governs the type only as the target of an operation. A relation written
through a foreign key into such a type still writes its rows inside the batch, and its
persister joins the batch's transaction as it does for any other type.

The [OpenAPI document](openapi.md) follows both refusals. Such a type has no
`<Type>AtomicAdd` or `<Type>AtomicUpdate`, no branch in the `AtomicAddOperation`,
`AtomicUpdateOperation` or `AtomicResult` unions, and no error codes on `POST /operations` from
its writes. The shared remove and relationship operations refuse a `ref` naming it with a `not`
on its `type`. It keeps its `<Type>AtomicIdentifier`, and `ATOMIC_OPERATIONS_NOT_SUPPORTED` stays
documented on the endpoint. The schemas only refuse an operation that names the type in its
`ref`: one that addresses it by `href` still matches, and the batch refuses it at runtime. A type
that takes writes but has no persister is left out the same way. When every type taking a write
can join a batch, the document is the same as it always was, and when one can't, the document's
`x-generator` contract rises to the tier that describes these schemas. The Symfony bundle does the
same.

## Responses and errors

A successful batch is always a `200` with `atomic:results` in operation order. An operation
with nothing to return, such as a `remove`, has an empty result object `{}`, so a batch of
only bodyless operations is still a `200`, never a `204`. A failing operation aborts the whole batch: the transaction rolls back
and the response is the failing operation's JSON:API error, rendered through the standard
[error pipeline](errors.md). A [check before the commit](#checks-before-the-commit) that fails
aborts it the same way, after the last operation.

An error from `/operations` declares the extension on its `Content-Type`, as
`application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"`, only when the request named
it, in the `Content-Type` `ext` or in the `ext` of any `Accept` range. The renderer reads the
headers itself, because some errors come before negotiation runs, such as a `405` for a method
other than `POST` or a `401` from the `auth` middleware. A request that never named the
extension gets a plain `application/vnd.api+json` error. A `415` or `406` never declares it,
because negotiation failed. Errors from a batch that got past negotiation, such as an empty or
malformed batch, an unknown query parameter, a pre-flight refusal or a rolled-back operation,
always declare it, since both headers named it. The Symfony bundle applies the same rule.

A `?fields[type]` parameter on `/operations` narrows each result's resource, its
[selected keys](resources.md#nested-fieldsets) included, and a batch that
narrows an attribute advertises the Nested Fieldsets profile on its `Content-Type`. A key the
attribute doesn't accept is the `400` `FIELDSET_MEMBER_UNRECOGNIZED` before any operation runs.
An `?include` is not processed, so a result never carries `included`.

## In the OpenAPI document

The `/operations` endpoint is projected into the document with the atomic extension declared,
so a client generator knows the batch shape. See [openapi](openapi.md).
