# Errors

Every failure on a JSON:API route renders as a spec-compliant JSON:API **error document**.
The package registers a **route-scoped renderable** on Laravel's exception handler that owns
errors only on JSON:API routes, the ones where
[`$request->isJsonApi()`](routing.md#is-this-a-json-api-route) is true. Your app's own error
handling elsewhere is untouched. The error model, the status catalogue, and the pointer
conventions are core's (see core
[errors](https://github.com/haddowg/json-api/blob/main/docs/errors-and-exceptions.md)); this page covers the
Laravel mapping.

## The mapping pipeline

An exception thrown on a JSON:API route is mapped in order, first match wins:

1. **A core `JsonApiExceptionInterface`** renders natively at its own status (a
   `ResourceNotFound` → `404`, a validation bag → `422`, a `ClientGeneratedIdRequired` →
   `403`, …) — never intercepted or overridden.
2. **Your tagged exception mappers** — first non-null result wins (below).
3. **A `401` or `403`** renders through core's `AuthenticationRequired` or `AccessDenied`,
   so it carries the stable code `AUTHENTICATION_REQUIRED` or `ACCESS_DENIED`. That covers
   Laravel's `AuthenticationException` and `AuthorizationException` (a denied policy or
   Gate) as well as any `HttpExceptionInterface` with that status, such as `abort(403)`.
   Laravel turns an `AuthorizationException` into a `403` HTTP exception before the
   renderable sees it, so both paths end up here. The title is `Unauthorized` or
   `Forbidden`, and the exception's message becomes the `detail` only under `app.debug`.
4. **Any other Laravel/Symfony `HttpExceptionInterface`** (a `NotFoundHttpException`,
   `ConflictHttpException`, …) maps to a status-keyed error with no `code`.
5. **Anything else → `500`** via core's `InternalServerError`, with
   `{exception, file, line, trace}` in the error `meta` **gated on `app.debug`**.

```json
{ "errors": [ {
  "status": "404",
  "title": "Not Found",
  "detail": "No albums resource matches the id \"999\"."
} ] }
```

### Headers from HTTP exceptions

A Laravel or Symfony `HttpExceptionInterface` keeps its own headers on the JSON:API
response, whichever step above renders it, your mappers included. So `auth.basic` still
sends its `WWW-Authenticate: Basic` challenge with the `401`, and `throttle` still sends
`Retry-After` and its `X-RateLimit-*` headers with the `429`. Only `Content-Type` and
`Content-Length` come from the JSON:API rendering. The headers don't change the status or
the body.

A denied policy check renders as:

```json
{ "errors": [ {
  "status": "403",
  "code": "ACCESS_DENIED",
  "title": "Forbidden"
} ] }
```

### A method the path does not accept

A `PATCH` to a read-only type, or a `POST` to a relationship on one, has no route: the
package registers only the routes a type allows, so Laravel's router finds the path and
throws a `405` before any route matches. The renderable still owns it. It asks the router
which route each method in the `Allow` header reaches on that path, and when one of them is
a JSON:API route it renders core's `MethodNotAllowed` under that route's server:

```json
{ "errors": [ {
  "status": "405",
  "code": "METHOD_NOT_ALLOWED",
  "title": "Method Not Allowed",
  "detail": "The method PATCH is not allowed on this path, which accepts GET, HEAD."
} ] }
```

The response keeps Laravel's `Allow` header. The method is refused before content
negotiation, so the document is JSON:API whatever the `Accept` header asks for. On the atomic
endpoint it declares the atomic `ext` when the request named it on `Content-Type` or `Accept`,
and is plain JSON:API otherwise (see [atomic operations](atomic-operations.md#responses-and-errors)). A path
whose routes are none of them JSON:API endpoints, such as a route of your own under the same
prefix, keeps Laravel's own `405`. The OpenAPI document catalogues `METHOD_NOT_ALLOWED` but
lists no `405` response on any operation, since an operation is one method on one path.

Because the exception reaches this renderable through Laravel's handler, Laravel has already
logged an unexpected `500` — the renderable does not log again (no double logging).

## Throwing an error from your code

Throw a standard Laravel/Symfony HTTP exception and it maps by status. The example's
`playlists` before-delete guard refuses a non-empty playlist with a `409`:

```php
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

throw new ConflictHttpException('Cannot delete a playlist that still has tracks.');
```

The message becomes the error `detail` (debug-gated for a `500`, always present for a
4xx). For full control, throw a core `JsonApiExceptionInterface` with your own error
objects, pointers, and meta.

## Custom exception mappers

Map your own domain or third-party exceptions to a JSON:API error by implementing
`ExceptionMapperInterface` and tagging it — the extension point that runs at step 2, before the
generic arms:

```php
use haddowg\JsonApiLaravel\Exception\ExceptionMapperInterface;
use haddowg\JsonApi\Response\ErrorResponse;

final class PaymentFailedMapper implements ExceptionMapperInterface
{
    public function map(\Throwable $throwable): ?ErrorResponse
    {
        if (! $throwable instanceof PaymentFailed) {
            return null;   // not mine — fall through
        }

        return ErrorResponse::fromErrors(/* … a core Error VO at 402 … */);
    }
}
```

Register it in a service provider by binding + tagging with `jsonapi.exception_mapper`:

```php
$this->app->bind(PaymentFailedMapper::class);
$this->app->tag([PaymentFailedMapper::class], 'jsonapi.exception_mapper');
```

Returning `null` falls through to the next mapper, then the generic arms. This is how you map
an exception without decorating the whole renderer.

## Documenting your own error codes

Core catalogues its own error codes in the generated OpenAPI document: the codes at one
status sharing a `source` member and declared `meta` form one named shape (`Error404`,
`Error400Parameter`), each code a `const` branch of the shape's `code`, and
`ErrorDocument.errors.items` offers the shapes by an `anyOf` a generated client can dispatch
on. The package's own codes are catalogued beside them: `VALIDATION_FAILED` on creates,
updates, relationship writes, actions that take a document and `POST /operations`, and the
Atomic Operations codes (`ATOMIC_HREF_INVALID`, `ATOMIC_HREF_UNRESOLVABLE`,
`ATOMIC_OPERATION_NOT_EXPOSED`, `ATOMIC_OPERATIONS_NOT_SUPPORTED`,
`ATOMIC_OPERATIONS_UNAVAILABLE`, `ATOMIC_TARGET_TYPE_UNKNOWN` and
`ASYNC_WRITE_IN_ATOMIC_OPERATION`) on `POST /operations` alone. Your application's codes join
them when you say where they are.

Each of core's codes is offered only on the operations that can raise it, and the package
tells core what decides that from its own runtime:

- `ACCESS_DENIED` appears on an operation an ability the `Authorizer` enforces can refuse: a
  declared `policy:` or renamed ability, an ability declared `true`, which says something
  outside the package enforces it, or the model's policy or a `Gate::define()` the convention
  name finds. That covers a relation's `security(read:, mutate:)` and `view{Relation}`
  ability on its endpoints and on linkage a create or update sets, the related type's
  `update` on a member a write takes from another parent and on an attribute flattened onto a
  related row, the related type's `viewAny` on a to-many's reads, and an action's `ability`.
  `can` middleware on the route adds it too.
- `AUTHENTICATION_REQUIRED` appears on a route behind `auth` or `auth.basic` middleware. A
  policy refuses with `403` whoever calls, so no ability adds it.
- `FULL_REPLACEMENT_PROHIBITED` and `REMOVAL_PROHIBITED` from the data layer appear on an
  inverse foreign key (`HasOne`, `HasMany` and their morph twins) whose column is `NOT NULL`,
  read from the database's schema. A relation with a `fillUsing()` hook, or an identified
  `MorphToMany`, never offers them, since the persister doesn't write it through that key.
- `RESOURCE_NOT_FOUND` appears on a create whose linkage can name a missing resource: a
  related type a provider of your own serves, one with an id encoder or an integer key, or a
  model with global scopes.
- An `include` that reaches a relation or related type the caller may not read never
  refuses the request: the relationship renders its links with no data, so it adds
  neither code.
- `INCLUSION_NOT_ALLOWED` and `INCLUSION_DEPTH_EXCEEDED` follow the root type's allowed and
  excluded include paths and maximum depth, and `jsonapi.max_include_depth`.
- `REQUEST_BODY_INVALID_JSON_API` appears on creates and updates, whose `attributes`,
  `relationships` and `meta` the handler checks are objects. No response is validated, so the
  `RESPONSE_BODY_INVALID_*` codes appear nowhere.

What the package can't see offers the codes it might raise: a middleware it doesn't know, a
persister of your own, or a table that isn't there when the document is built. Export the
document with the database migrated and the detachment codes follow the schema.
A persister of your own that implements
[`DeclaresWriteRefusalsInterface`](custom-data-providers.md#the-write-interface) answers for
itself, so the detachment codes and the linkage `404` appear only where it says it can raise
them.

An error that wants a place in the catalogue implements core's `DescribedErrorInterface`,
which reads the code, status and title off the class — nothing is constructed to describe
it:

```php
use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Exception\DescribedErrorInterface;
use haddowg\JsonApi\Exception\ErrorDescriptor;

final class PaymentRequired extends AbstractJsonApiException implements DescribedErrorInterface
{
    public function __construct()
    {
        parent::__construct('This operation requires an active subscription.', self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: 'PAYMENT_REQUIRED', status: 402, title: 'Payment required');
    }

    public function getErrors(): array
    {
        return [self::describe()->toError(detail: $this->getMessage())];
    }
}
```

Discovery finds it if it lives under a scanned path, so add the directory your exceptions
live in:

```php
// config/jsonapi.php
'discovery' => [
    'paths' => [
        app_path('JsonApi'),
        app_path('Exceptions'),
    ],
],
```

Nothing outside those paths is scanned. An exception reaches your published contract
because you pointed discovery at it, never because it happens to exist — a described
error left in a test fixture or a scratch namespace would otherwise become part of the
API's contract by accident.

For a class no scan reaches — one in a package, one generated into a cache directory —
name it directly from a service provider's `register()`:

```php
JsonApi::register([\Acme\Billing\Exception\CardDeclined::class]);
```

Discovered error classes ride the same snapshot as everything else, so `jsonapi:optimize`
caches them and a `route:cache`d app documents exactly the codes a scanning one does. An
exception class belongs to no server, so its code is documented on every server. See
[optimize](optimize.md).

Two classes claiming the same `code` string fails loudly rather than merging
last-one-wins: a `code` is what a client dispatches on, so publishing one class's status
and title under another's would be a lie. The catalogue stays **open** either way — the
`anyOf` leads with the generic `Error`, so an error carrying a code you never declared is
still a valid error object.

### Scoping a code to the operations that raise it

A catalogued code is offered by every operation's error response for its status. When only
some operations raise it, scope it, and the document offers it on those operations alone.
Each covered operation gets its own error document for the code's status, named for the
operation, such as `ArticlesUpdate409`, and an inline response that uses it, gaining that
status if it did not advertise it. Every other operation keeps the shared response, unless
one of core's own feature codes, such as `CURSOR_MALFORMED` on a cursor-paged read, already
gives it a document of its own for that status.

For an error you own, declare the scope on its descriptor. A discovered or registered class
keeps the scope its descriptor declares:

```php
use haddowg\JsonApi\Exception\ErrorScope;

public static function describe(): ErrorDescriptor
{
    return new ErrorDescriptor(
        code: 'ARTICLE_LOCKED',
        status: 409,
        title: 'Article locked',
        scope: ErrorScope::on('articles', 'update', 'delete'),
    );
}
```

`ErrorScope::on()` names operations of one type (`update`, `fetchRelated.author`,
`action.publish.post`), or all of them when it names none; `ErrorScope::kinds()` covers
operations of a kind on every type, and `and()` combines scopes.

For an error you do not own, such as one a package ships unscoped, catalogue it through
core's `ScopedErrorSource`, whose scope replaces the descriptor's. Bind it in a service
provider's `register()` and tag it `jsonapi.error_source`
(`JsonApiServiceProvider::ERROR_SOURCE_TAG`):

```php
use haddowg\JsonApi\Exception\ErrorScope;
use haddowg\JsonApi\Exception\ScopedErrorSource;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;

public function register(): void
{
    $this->app->singleton(
        'app.jsonapi.card_declined',
        static fn(): ScopedErrorSource => new ScopedErrorSource(
            ErrorScope::on('orders', 'action.purchase.post'),
            \Acme\Billing\Exception\CardDeclined::class,
        ),
    );
    $this->app->tag('app.jsonapi.card_declined', JsonApiServiceProvider::ERROR_SOURCE_TAG);
}
```

The tag takes any core `ErrorCatalogSourceInterface`, so a source of your own that computes
its class list works the same way. Tagged sources join the catalogue after the discovered
errors, in registration order, and on every server. They are objects the container builds,
not discovery data, so `jsonapi:optimize` snapshots none of them and they are read on each
build of the document. See core's
[scoping a code to the operations that raise it](https://github.com/haddowg/json-api/blob/main/docs/openapi.md#scoping-a-code-to-the-operations-that-raise-it)
for the projection in full.

## Content negotiation and query errors

The request layer rejects a bad request before your code runs, all as JSON:API errors: a
wrong `Accept` is a `406`, a wrong or missing `Content-Type` on a `POST` or on a write with a
body a `415` ([which requests](actions.md#which-requests-must-name-their-media-type)), an unknown query-parameter family a
`400` (strict query parameters — see [configuration](configuration.md)), a malformed document
a `400`/`422`, and an over-deep `?include` a `400`.

## Localizing and overriding error copy

Every error's `title` and `detail` are message templates core resolves per stable error
`code`
([core's guide](https://github.com/haddowg/json-api/blob/main/docs/errors-and-exceptions.md#localizing-and-overriding-error-copy)).
The package binds that seam to the **Laravel translator** automatically: localize or rebrand
any error's copy through ordinary translation files in the `jsonapi-errors` group, keyed by
code:

```php
// lang/fr/jsonapi-errors.php
return [
    'RESOURCE_NOT_FOUND' => ['title' => 'Ressource introuvable'],
    'MEDIA_TYPE_UNSUPPORTED' => [
        'detail' => "Le type de média '{mediaType}' n'est pas supporté.",
    ],
    'VALIDATION_FAILED' => ['title' => 'Entité non traitable'],
];
```

Only the human copy moves: an error's `code` and `status` are never touched, and a line you
don't provide falls back to core's inline English — per slot, so a partial translation is
fine. The values are **templates**: a `{placeholder}` is filled from the error's context
*after* lookup (a media type, an id), so write `{mediaType}`, not Laravel's `:mediaType` (no
replacements are passed to the translator). The placeholder names available per code are
listed in core's
[errors-and-exceptions](https://github.com/haddowg/json-api/blob/main/docs/errors-and-exceptions.md#localizing-and-overriding-error-copy).

The lookup uses the app's current locale, so `Accept-Language` negotiation is the framework's
job — set the locale with Laravel's usual `App::setLocale()` (or a locale middleware) and each
request renders in its language. Because the resolver is applied uniformly to every error, the
validator's `422` `VALIDATION_FAILED` title localizes through the very same group. With no
`jsonapi-errors` lines the seam is inert and errors render in English exactly as before.

### Date messages

A value that is not the date it should be, whether a temporal attribute on a write or a date
filter's bound or value, has one message per kind of date, such as `This value is not a date
like 2026-10-01.` Its `source` says which value it was. Each kind has its own line below the
error's code, nested beside the code's `detail`, and its `{example}` placeholder holds the
field's or filter's declared example, or a fixed one:

```php
// lang/fr/jsonapi-errors.php
return [
    'ATTRIBUTE_VALUE_INVALID' => [
        'date_time' => ['detail' => "Cette valeur n'est pas une date-heure RFC 3339 avec décalage, comme {example}."],
        'date' => ['detail' => "Cette valeur n'est pas une date comme {example}."],
        'time' => ['detail' => "Cette valeur n'est pas une heure comme {example}."],
        'formatted_date_time' => ['detail' => "Cette valeur n'est pas une date-heure comme {example}."],
    ],
    'FILTER_VALUE_INVALID' => [
        'date' => ['detail' => "Cette valeur n'est pas une date comme {example}."],
    ],
];
```

A date attribute the validator refuses is a `422` under `VALIDATION_FAILED` and still uses
the `ATTRIBUTE_VALUE_INVALID` lines, so one translation covers it wherever it is caught. A
missing kind falls back to the code's own `detail` and then to the English default.
