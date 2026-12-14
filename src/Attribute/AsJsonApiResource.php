<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Attribute;

use haddowg\JsonApi\OpenApi\Metadata\CreateResponse;
use haddowg\JsonApi\OpenApi\Metadata\DeleteResponse;
use haddowg\JsonApi\OpenApi\Metadata\FetchCollectionResponse;
use haddowg\JsonApi\OpenApi\Metadata\FetchOneResponse;
use haddowg\JsonApi\OpenApi\Metadata\OperationExample;
use haddowg\JsonApi\OpenApi\Metadata\OperationResponseInterface;
use haddowg\JsonApi\OpenApi\Metadata\OperationResponses;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\UpdateResponse;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * Optional metadata for a JSON:API resource. Discovery is zero-config by default
 * (any {@see \haddowg\JsonApi\Resource\AbstractResource} under a scanned path is
 * auto-registered); this attribute is only needed to carry extras — assigning the
 * resource to one or more named servers, overriding the exposed operation set, or
 * marking a type read-only.
 *
 * `server` names the server(s) this resource is exposed on: a single server name,
 * a list of names (the same type may join several servers at once), or `null` for
 * the implicit `default` server.
 *
 * The resource `type` is normally read from the class's static `$type`; the optional
 * `type` here is a declaration-site override for the rare case that differs.
 *
 * `model` names the Eloquent model this type maps to for the reference
 * [Eloquent data layer]{@see \haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider}
 * — the twin of the Symfony bundle's `entity:` (read by its `DoctrineEntityMapPass`).
 * It is the middle tier of the three-tier model resolution: an explicit
 * `JsonApi::provider()`/`persister()` registration shadows it, and a type declaring
 * neither falls back to the convention guess (`albums` → `App\Models\Album` under the
 * configurable `jsonapi.eloquent.model_namespace`). Declare it when the type and model
 * names diverge — including the "two types, one model" pattern, where convention cannot
 * guess the shared model.
 *
 * `serializer` / `hydrator` override how this type is serialized / hydrated: a
 * resource declares a custom {@see \haddowg\JsonApi\Serializer\SerializerInterface}
 * and/or {@see \haddowg\JsonApi\Hydrator\HydratorInterface} (each container-constructed,
 * so it may have constructor dependencies) when the field DSL cannot express the wire
 * shape. The generic CRUD engine then drives reads/writes for the type through the
 * override instead of the resource's field inventory, while the *other* concern stays
 * field-driven — the twin of the Symfony bundle's escape hatch.
 *
 * `operations` is the exposed operation allow-list: the {@see Operation} cases this
 * type serves, one route emitted per case. An empty array means the default — all
 * five operations. A type that serves none declares `relatedOnly` instead.
 *
 * `readOnly` is an intent-named shorthand for the common "suppress every write"
 * case: `readOnly: true` restricts the type to the two fetch operations
 * ({@see Operation::FetchCollection} and {@see Operation::FetchOne}) without
 * importing the enum. It is mutually exclusive with a non-empty `operations` list;
 * declaring both is a constructor {@see \LogicException}.
 *
 * `relatedOnly` declares a type that serves **no endpoint of its own**: it is reached only
 * as another type's related or included resources, or as a custom action's `inputType`.
 * No CRUD, relationship or related route is registered for it, its resources render no
 * `self` link and its relationship objects no links, and the OpenAPI document gives it
 * no paths. It still gets its write components when an action takes it as input.
 * Combining it with a non-empty `operations` list or `readOnly` is a constructor
 * {@see \LogicException}, and mounting a custom action on it fails discovery.
 *
 * `atomic: false` keeps the type out of Atomic Operations batches even when its persister
 * is transactional, for a write that must run in a request of its own. A batch naming it
 * is refused with `403 ATOMIC_OPERATIONS_NOT_SUPPORTED` before any write, and the OpenAPI
 * document leaves it out of the batch's schemas, as it does a type whose persister is not
 * transactional.
 *
 * **Authorization** (policy-first). By default a type is authorized
 * through the model's Gate-registered policy at each lifecycle point
 * (list→`viewAny`, read→`view`, create→`create`, update→`update`, delete→`delete`);
 * a type with no policy is inert (no check). Two additive overrides tune this:
 *  - `policy` names a dedicated API policy class invoked directly (container-resolved,
 *    honouring its `before()`), leaving the application's `Gate::policy()` mapping
 *    untouched — the provider-agnostic seam a POPO-backed type uses.
 *  - `abilities` renames the ability for one or more operations, keyed by
 *    {@see Operation} case value: a `string` is the Gate ability name checked for that
 *    operation (so `Gate::define()` works too), `false` disables the check for that
 *    operation entirely, and `true` documents the operation as secured (an external
 *    firewall/middleware enforces it) WITHOUT the package's Gate enforcing it — projected
 *    into the OpenAPI document as secured + `401`, the byte-compat twin of the bundle's
 *    documentation-only security marker.
 *
 * **Response headers** (declarative cache + RFC 8594
 * deprecation/sunset). `cacheHeaders` declares HTTP cache directives for the type's
 * safe (`GET`) reads — `max_age`/`s_maxage`/`public`/`private`/`no_cache`/
 * `must_revalidate`/`vary` — with an optional nested `operations` map keying a
 * per-read-shape override (`collection`/`read`/`related`/`relationship`) over the
 * resource-level directives. They layer over the global
 * `jsonapi.defaults.cache_headers` and are applied only to a successful `GET`
 * (never a write or an error). `deprecation`/`sunset`/`sunsetLink` declare the IETF
 * Deprecation header field + RFC 8594 `Sunset` (+ its companion `Link`), emitted on
 * **every** response for the type (reads and writes alike): `deprecation: true`
 * emits a bare `Deprecation: true`, `deprecation: '<date>'` the date; `sunset` the
 * `Sunset` HTTP-date; `sunsetLink` the companion sunset `Link`.
 *
 * **OpenAPI tags**. `tags` declares the OpenAPI tag names the type's
 * operations are grouped under; an empty list falls back to the humanized-type default
 * ({@see \haddowg\JsonApiLaravel\OpenApi\Metadata\TagNameResolver}). A custom action that
 * declares no tags of its own inherits the mount type's explicit tags (then the humanized
 * default) — the same resolution the Symfony bundle applies — so the projected document is
 * byte-compatible with the bundle's for an identically-tagged domain.
 *
 * **OpenAPI vendor extensions.** `extensions` declares `x-` members stamped on every
 * operation the document emits for the type: its CRUD operations, its related and
 * relationship endpoints, and its custom actions. `operationExtensions` adds members to one
 * operation, merged over `extensions` (the operation's value wins on a shared key). Its key is
 * an {@see Operation} case value such as `Create`, or an operation name as `operationExamples`
 * takes, such as `fetchRelated.agencies`. `Create` and `create` name the same operation, so
 * naming it both ways is a constructor {@see \InvalidArgumentException}, as is an unknown name;
 * a CRUD operation the type does not expose is a {@see \LogicException}, and core fails the
 * projection for a relation the type does not have. Every key must start with `x-`, and the
 * `x-oai-`/`x-oas-` prefixes are reserved; values must be scalars, `null` or arrays of them
 * so they survive the discovery cache.
 *
 * **Singular noun.** `singular` names one resource of the type in the generated OpenAPI prose
 * ("Fetch a media item") when the inflected singular of the type name reads badly. It is the
 * declaration-site equivalent of the resource's
 * {@see \haddowg\JsonApi\Resource\AbstractResource::getSingularName()} method hook, which wins
 * when both are present. A blank value is a constructor {@see \LogicException}.
 *
 * **Operation examples.** The OpenAPI document carries a generated example on each operation,
 * built from the fields' declared examples. `operationExamples` replaces or removes one, keyed
 * by operation name: `fetchCollection`, `fetchOne`, `create`, `update`, `delete`, and for a
 * relation `fetchRelated.<relation>`, `fetchRelationship.<relation>`,
 * `updateRelationship.<relation>`, `addRelationship.<relation>` or
 * `removeRelationship.<relation>`. An {@see OperationExample} replaces the parts it names;
 * `false` or `null` removes the operation's example. An unknown name, or a CRUD operation the
 * type does not expose, is a constructor {@see \LogicException}; core fails the projection for
 * a relation the type does not have.
 *
 * **OAuth scopes.** `operationScopes` names the scopes an operation needs, keyed exactly like
 * `operationExamples`, overriding the application's
 * {@see \haddowg\JsonApi\Scope\OperationScopeResolverInterface} for that operation. `[]`
 * declares that it needs none. `fetchOne` and `fetchCollection` may be named even when the type
 * does not expose them, because an `?include` reaching the type is checked against them.
 *
 * **Deprecation.** `deprecation` marks the whole type deprecated in the OpenAPI document as well
 * as in the headers: every operation of the type, its custom actions included, carries
 * `deprecated: true`. A `sunset` adds a sentence naming the date to each operation's
 * description. `deprecatedOperations` deprecates single operations by name, in the grammar
 * `operationExamples` is keyed by. Each one is marked in the document, and a response to it
 * carries `Deprecation: true` and any `Sunset` the type declares. An unknown name, a name given
 * twice, or a CRUD operation the type does not expose is a constructor {@see \LogicException};
 * core fails the projection for a relation the type does not have. An action declares its own
 * deprecation through {@see AsJsonApiAction}.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsJsonApiResource
{
    /** @var list<OperationResponseInterface> the resolved create success-response override (empty = the default `201`) */
    public array $create;

    /** @var list<OperationResponseInterface> the resolved update success-response override (empty = the default `200`) */
    public array $update;

    /** @var list<OperationResponseInterface> the resolved delete success-response override (empty = the default `204`) */
    public array $delete;

    /** @var list<OperationResponseInterface> the resolved fetch-one success-response override (empty = the default `200`) */
    public array $fetchOne;

    /** @var list<OperationResponseInterface> the resolved fetch-collection success-response override (empty = the default `200`) */
    public array $fetchCollection;

    /** @var SoftDeletes|null the resolved soft-delete configuration (null = not soft-deletable); `softDeletes: true` normalises to a default {@see SoftDeletes} */
    public ?SoftDeletes $softDeletes;

    /**
     * @param string|list<string>|null   $server       the server name(s) exposing this type (null = the implicit `default`)
     * @param class-string<\Illuminate\Database\Eloquent\Model>|null $model the Eloquent model this type maps to for the reference Eloquent layer (null = the convention guess under `jsonapi.eloquent.model_namespace`)
     * @param class-string<\haddowg\JsonApi\Serializer\SerializerInterface>|null $serializer a custom serializer for this type (container-constructed); reads render through it while writes stay field-driven
     * @param class-string<\haddowg\JsonApi\Hydrator\HydratorInterface>|null     $hydrator   a custom hydrator for this type (container-constructed); writes hydrate through it while reads stay field-driven
     * @param list<Operation>            $operations   the exposed operation allow-list (empty = all five); mutually exclusive with `readOnly`
     * @param bool                       $readOnly     shorthand restricting the type to the two fetch operations; mutually exclusive with a non-empty `operations`
     * @param class-string|null          $policy       a dedicated API policy class invoked directly for every operation (null = the model's Gate-registered policy, or inert if none)
     * @param array<string, string|bool> $abilities   per-operation ability override keyed by {@see Operation} case value: a string renames the Gate ability, `false` disables the check, `true` documents it as secured (external enforcement) without the package's Gate enforcing it
     * @param array<string, mixed>       $cacheHeaders declarative HTTP cache directives for GET reads (`max_age`/`s_maxage`/`public`/`private`/`no_cache`/`must_revalidate`/`vary`), with an optional nested `operations` per-read-shape override map; empty = none
     * @param bool|string|null           $deprecation  IETF Deprecation-header deprecation: `true` (bare header), a date string (`Deprecation: <date>`), or null (none)
     * @param string|null                $sunset       RFC 8594 sunset HTTP-date (`Sunset: <date>`), or null
     * @param string|null                $sunsetLink   a URI for the companion `Link: <uri>; rel="sunset"` (emitted only when `sunset` is set)
     * @param list<string>               $tags         the OpenAPI tag names this type's operations are grouped under (empty = the humanized-type default)
     * @param CreateResponse|list<CreateResponse>|null                   $create          the create (`POST`) success response(s) this type advertises (null = the default `201`); use {@see \haddowg\JsonApi\OpenApi\Metadata\Accepted} for an async `202`, {@see \haddowg\JsonApi\OpenApi\Metadata\NoContent} for a client-id `204`
     * @param UpdateResponse|list<UpdateResponse>|null                   $update          the update (`PATCH`) success response(s) (null = the default `200`)
     * @param DeleteResponse|list<DeleteResponse>|null                   $delete          the delete (`DELETE`) success response(s) (null = the default `204`)
     * @param FetchOneResponse|list<FetchOneResponse>|null               $fetchOne        the fetch-one (`GET /{type}/{id}`) success response(s) (null = the default `200`); use {@see \haddowg\JsonApi\OpenApi\Metadata\SeeOther} for an async-completion `303`
     * @param FetchCollectionResponse|list<FetchCollectionResponse>|null $fetchCollection the fetch-collection (`GET /{type}`) success response(s) (null = the default `200`)
     * @param array<string, mixed>                                       $extensions      OpenAPI vendor extensions (`x-…`) stamped on every operation of this type, custom actions included
     * @param array<string, array<string, mixed>>                        $operationExtensions per-operation vendor extensions keyed by {@see Operation} case value or core operation name, merged over `extensions`
     * @param string|null                                                $singular        the noun the generated OpenAPI prose uses for one resource, as words without an article (null = inflected from the type name)
     * @param array<string, OperationExample|false|null>                $operationExamples the OpenAPI example overrides keyed by operation name: an {@see OperationExample} replaces the parts it names, `false` or `null` removes the example
     * @param array<string, list<string>>                                $operationScopes the OAuth scopes each named operation needs, keyed like `operationExamples`; `[]` declares none
     * @param list<string>                                               $deprecatedOperations the operations deprecated on their own, named like the `operationExamples` keys
     * @param bool|SoftDeletes                                           $softDeletes     opt this type into first-class soft deletes: `true` (or a configured {@see SoftDeletes}) synthesizes the `restore`/`force-delete` actions (`DELETE` stays a recoverable soft delete); `false` (the default) leaves the type unaffected
     * @param bool                                                       $relatedOnly     the type serves no endpoint of its own, only as a related, included or action input type; mutually exclusive with a non-empty `operations` and with `readOnly`
     * @param bool                                                       $atomic          `false` keeps the type out of Atomic Operations batches: a batch naming it is refused up front and the OpenAPI document leaves it out of the batch's schemas
     */
    public function __construct(
        public ?string $type = null,
        public string|array|null $server = null,
        public ?string $model = null,
        public ?string $serializer = null,
        public ?string $hydrator = null,
        public array $operations = [],
        public bool $readOnly = false,
        public ?string $policy = null,
        public array $abilities = [],
        public array $cacheHeaders = [],
        public bool|string|null $deprecation = null,
        public ?string $sunset = null,
        public ?string $sunsetLink = null,
        public array $tags = [],
        CreateResponse|array|null $create = null,
        UpdateResponse|array|null $update = null,
        DeleteResponse|array|null $delete = null,
        FetchOneResponse|array|null $fetchOne = null,
        FetchCollectionResponse|array|null $fetchCollection = null,
        bool|SoftDeletes $softDeletes = false,
        public array $extensions = [],
        public array $operationExtensions = [],
        public ?string $singular = null,
        public array $operationExamples = [],
        public array $operationScopes = [],
        public array $deprecatedOperations = [],
        public bool $relatedOnly = false,
        public bool $atomic = true,
    ) {
        if ($singular !== null && \trim($singular) === '') {
            throw new \LogicException(
                'AsJsonApiResource singular must be a non-blank noun (e.g. "media item"); '
                . 'omit it to inflect the singular from the type name.',
            );
        }

        if ($readOnly && $operations !== []) {
            throw new \LogicException(
                'AsJsonApiResource declares both readOnly: true and a non-empty operations list; '
                . 'they are mutually exclusive — drop one. Use readOnly for the two fetch operations, '
                . 'or operations for a precise allow-list.',
            );
        }

        if ($relatedOnly && ($operations !== [] || $readOnly)) {
            throw new \LogicException(\sprintf(
                'AsJsonApiResource declares relatedOnly: true together with %s; a related-only type serves no '
                . 'endpoint of its own, so drop one.',
                $readOnly ? 'readOnly: true' : 'a non-empty operations list',
            ));
        }

        $this->create = self::normalizeResponses(OperationType::Create, $create);
        $this->update = self::normalizeResponses(OperationType::Update, $update);
        $this->delete = self::normalizeResponses(OperationType::Delete, $delete);
        $this->fetchOne = self::normalizeResponses(OperationType::FetchOne, $fetchOne);
        $this->fetchCollection = self::normalizeResponses(OperationType::FetchCollection, $fetchCollection);

        // `softDeletes: true` is shorthand for a default configuration; `false` opts out.
        $this->softDeletes = match ($softDeletes) {
            false => null,
            true => new SoftDeletes(),
            default => $softDeletes,
        };

        $this->assertResponsesExposed($operations, $readOnly);
        $this->assertExtensionsValid($operations, $readOnly);
        OperationExamples::assertValid(
            'AsJsonApiResource',
            $this->operationExamples,
            self::exposedOperations($operations, $readOnly, $this->relatedOnly),
            'add it to `operations` (or drop `readOnly`)',
        );
        OperationScopes::assertValid(
            'AsJsonApiResource',
            $this->operationScopes,
            self::exposedOperations($operations, $readOnly, $this->relatedOnly),
            'add it to `operations` (or drop `readOnly`)',
        );
        DeprecatedOperations::assertValid(
            'AsJsonApiResource',
            $this->deprecatedOperations,
            self::exposedOperations($operations, $readOnly, $this->relatedOnly),
            'add it to `operations` (or drop `readOnly`)',
        );
    }

    /**
     * @param list<Operation> $operations
     */
    private function assertExtensionsValid(array $operations, bool $readOnly): void
    {
        VendorExtensions::assertValid(
            'AsJsonApiResource',
            $this->extensions,
            $this->operationExtensions,
            self::exposedOperations($operations, $readOnly, $this->relatedOnly),
            'add it to `operations` (or drop `readOnly`)',
        );
    }

    /**
     * @param list<Operation> $operations
     *
     * @return list<string>
     */
    private static function exposedOperations(array $operations, bool $readOnly, bool $relatedOnly): array
    {
        return match (true) {
            $relatedOnly => [],
            $readOnly => [Operation::FetchCollection->value, Operation::FetchOne->value],
            default => \array_map(static fn(Operation $op): string => $op->value, $operations !== [] ? $operations : Operation::cases()),
        };
    }

    /**
     * Normalises a declared response override into a validated list: a single response
     * object becomes a one-element list, `null` an empty list (the operation keeps its
     * default). A non-empty set is validated by core's {@see OperationResponses} — spec-valid
     * status codes only, no duplicates, at most one asynchronous `202` — so an illegal
     * declaration fails loudly at discovery rather than producing a malformed document.
     *
     * @param OperationResponseInterface|list<OperationResponseInterface>|null $declared
     *
     * @return list<OperationResponseInterface>
     */
    private static function normalizeResponses(OperationType $operation, OperationResponseInterface|array|null $declared): array
    {
        if ($declared === null) {
            return [];
        }

        $responses = $declared instanceof OperationResponseInterface ? [$declared] : \array_values($declared);
        foreach ($responses as $response) {
            if (!$response instanceof OperationResponseInterface) {
                throw new \InvalidArgumentException(\sprintf(
                    'Every %s response override must implement %s.',
                    $operation->value,
                    OperationResponseInterface::class,
                ));
            }
        }

        OperationResponses::validate($operation, $responses);

        return $responses;
    }

    /**
     * Guards that a response override is declared only for an exposed operation: a
     * `create`/`update`/`delete` override on a `readOnly` type, or any override for an
     * operation absent from a non-empty `operations` allow-list, is a configuration error
     * rather than a silently ignored declaration.
     *
     * @param list<Operation> $operations
     */
    private function assertResponsesExposed(array $operations, bool $readOnly): void
    {
        $exposed = self::exposedOperations($operations, $readOnly, $this->relatedOnly);

        foreach ([
            Operation::Create->value => $this->create,
            Operation::Update->value => $this->update,
            Operation::Delete->value => $this->delete,
            Operation::FetchOne->value => $this->fetchOne,
            Operation::FetchCollection->value => $this->fetchCollection,
        ] as $operation => $responses) {
            if ($responses !== [] && !\in_array($operation, $exposed, true)) {
                throw new \LogicException(\sprintf(
                    'AsJsonApiResource declares a response override for the %s operation, but it is not exposed; '
                    . 'add it to `operations` (or drop `readOnly`).',
                    $operation,
                ));
            }
        }
    }
}
