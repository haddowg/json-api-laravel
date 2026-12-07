<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\OpenApi\Metadata;

use haddowg\JsonApi\Exception\ErrorCatalogSourceInterface;
use haddowg\JsonApi\OpenApi\Contact;
use haddowg\JsonApi\OpenApi\ExternalDocumentation;
use haddowg\JsonApi\OpenApi\License;
use haddowg\JsonApi\OpenApi\Metadata\AtomicOperationsMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\ContributesErrorCodes;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDocumentValidation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresExampleGeneration;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresLinkObjects;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresMaxIncludeDepth;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresMethodNotAllowed;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresOperationScopeTable;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresOperationSecurity;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresReadOnlyAttributeRejection;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationDataWithholding;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRemoteTypes;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresStrictQueryParameters;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresThroughReadSecurity;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\OpenApi\SecurityRequirement;
use haddowg\JsonApi\OpenApi\SecurityScheme;
use haddowg\JsonApi\OpenApi\Server;
use haddowg\JsonApi\OpenApi\Tag;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\RelationHop;
use haddowg\JsonApi\Resource\Through\PivotRowRelations;
use haddowg\JsonApi\Scope\ScopeTable;
use haddowg\JsonApiLaravel\Scope\ScopeTables;

/**
 * One server's worth of OpenAPI metadata, assembled by the {@see MetadataSource} into
 * a plain immutable carrier the core {@see \haddowg\JsonApi\OpenApi\OpenApiProjector}
 * consumes to build one document.
 *
 * The info / server / tag-definition / security members are config-shaped (carried
 * ready-made from {@see ServerDocumentConfig} + the resolved per-server base URI); the
 * type list carries the JSON:API semantics the projector interprets.
 *
 * It implements core's {@see ContributesErrorCodes} (a {@see ServerMetadataInterface}
 * that also names error sources) rather than the bare interface, so the application's own
 * described errors — the ones {@see \haddowg\JsonApiLaravel\Discovery\Discovery} found —
 * join core's in the projected catalogue, after the package's own ({@see BuiltInErrorSources}).
 *
 * It also implements core's {@see DeclaresLinkObjects}, so the links components describe
 * the form the server renders its built links in, and each example `describedby` points
 * into the same document URL the server's links do, and
 * {@see DeclaresReadOnlyAttributeRejection}, so the error catalogue lists the `403` a server
 * that refuses read-only attributes can answer. Through {@see DeclaresExampleGeneration} it
 * carries the `openapi.examples` switch, so a server can turn generated examples off.
 *
 * Through {@see DeclaresOperationScopeTable} it hands the projector the scope table the
 * server enforces. The table is fetched from {@see ScopeTables} only when it is read, because
 * building it needs this server's metadata. Without the service the table is empty, which
 * leaves the document unchanged.
 *
 * Through {@see DeclaresMethodNotAllowed} it says the exception renderer answers a method
 * a JSON:API path does not accept with a `405` error document, so the catalogue lists
 * `METHOD_NOT_ALLOWED`.
 *
 * Through {@see DeclaresRemoteTypes} it lists the remote types the server registers, so the
 * document carries their components stamped `x-remote`.
 *
 * And the runtime facts core's error coverage reads: which operations the route
 * middleware and the Gate can refuse ({@see DeclaresOperationSecurity}), whether query
 * parameters are strict, which documents are checked, and the default include depth.
 */
final readonly class ServerMetadata implements ContributesErrorCodes, DeclaresRemoteTypes, DeclaresLinkObjects, DeclaresReadOnlyAttributeRejection, DeclaresExampleGeneration, DeclaresOperationScopeTable, DeclaresMethodNotAllowed, DeclaresOperationSecurity, DeclaresThroughReadSecurity, DeclaresRelationDataWithholding, DeclaresStrictQueryParameters, DeclaresDocumentValidation, DeclaresMaxIncludeDepth, PivotRowRelations
{
    /**
     * @param list<Server>                  $servers
     * @param list<Tag>                     $tags
     * @param array<string, SecurityScheme> $securitySchemes
     * @param list<SecurityRequirement>     $defaultSecurity
     * @param list<TypeMetadataInterface>   $types
     * @param list<string>                  $profiles
     * @param list<ErrorCatalogSourceInterface> $errorSources
     * @param string|null                   $scopeServer the server whose scope table this is, null for every server's merged
     * @param (\Closure(?TypeMetadataInterface, OperationKey, bool): bool)|null $security answers whether the route middleware or the Gate can refuse an operation, with `ACCESS_DENIED` when the bool is true and `AUTHENTICATION_REQUIRED` otherwise; null answers yes
     * @param (\Closure(TypeMetadataInterface, RelationMetadataInterface): bool)|null $withholdsData answers whether some caller can be refused a relation's data on a parent's document; null answers yes
     * @param list<RemoteTypeDescriptor>    $remoteTypes the types the server renders but another server owns
     */
    public function __construct(
        private string $title,
        private string $version,
        private ?string $description,
        private ?Contact $contact,
        private ?License $license,
        private array $servers,
        private string $jsonApiVersion,
        private array $tags,
        private array $securitySchemes,
        private array $defaultSecurity,
        private ?ExternalDocumentation $externalDocs,
        private array $types,
        private ?AtomicOperationsMetadataInterface $atomicOperations = null,
        private array $profiles = [],
        private array $errorSources = [],
        private bool $rendersLinkObjects = true,
        private ?string $documentUrl = null,
        private bool $rejectsReadOnlyAttributes = false,
        private bool $generatesExamples = true,
        private ?ScopeTables $scopes = null,
        private ?string $scopeServer = null,
        private ?\Closure $security = null,
        private bool $strictQueryParameters = true,
        private bool $checksResourceObjectMembers = true,
        private ?int $maxIncludeDepth = null,
        private ?\Closure $through = null,
        private ?PivotRowRelations $pivotRows = null,
        private ?\Closure $withholdsData = null,
        private array $remoteTypes = [],
    ) {}

    public function remoteTypes(): array
    {
        return $this->remoteTypes;
    }

    public function canWithholdRelationData(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool
    {
        return $this->withholdsData === null || ($this->withholdsData)($type, $relation);
    }

    /**
     * The relation the pivot rows of `$relation` hold under `$member`, as the provider serving
     * its related type names it, so the projection resolves paths going on past a pivot row.
     */
    public function pivotRowRelation(PivotRelationInterface $relation, string $parentType, string $member): ?RelationInterface
    {
        return $this->pivotRows?->pivotRowRelation($relation, $parentType, $member);
    }

    public function canRefuseThrough(RelationHop $hop): bool
    {
        return $this->through !== null && ($this->through)($hop);
    }

    public function canDenyAccess(?TypeMetadataInterface $type, OperationKey $operation): bool
    {
        return $this->security === null || ($this->security)($type, $operation, true);
    }

    public function canRequireAuthentication(?TypeMetadataInterface $type, OperationKey $operation): bool
    {
        return $this->security === null || ($this->security)($type, $operation, false);
    }

    public function strictQueryParameters(): bool
    {
        return $this->strictQueryParameters;
    }

    /**
     * The package checks no request document against the JSON:API schema.
     */
    public function validatesRequestDocuments(): bool
    {
        return false;
    }

    /**
     * The CRUD handler refuses a create or update body whose members aren't objects.
     */
    public function checksResourceObjectMembers(): bool
    {
        return $this->checksResourceObjectMembers;
    }

    /**
     * The package never validates a response before sending it.
     */
    public function validatesResponseDocuments(): bool
    {
        return false;
    }

    public function maxIncludeDepth(): ?int
    {
        return $this->maxIncludeDepth;
    }

    public function scopeTable(): ScopeTable
    {
        if ($this->scopes === null) {
            return new ScopeTable();
        }

        return $this->scopeServer === null ? $this->scopes->combined() : $this->scopes->tableFor($this->scopeServer);
    }

    public function scopeScheme(): string
    {
        return $this->scopes?->scheme() ?? ScopeTables::DEFAULT_SCHEME;
    }

    public function scopeCatalog(): array
    {
        return $this->scopes?->catalog() ?? [];
    }

    public function generatesExamples(): bool
    {
        return $this->generatesExamples;
    }

    public function rejectsReadOnlyAttributes(): bool
    {
        return $this->rejectsReadOnlyAttributes;
    }

    public function rendersMethodNotAllowed(): bool
    {
        return true;
    }

    public function rendersLinkObjects(): bool
    {
        return $this->rendersLinkObjects;
    }

    public function documentUrl(): ?string
    {
        return $this->documentUrl;
    }

    /**
     * The package's own described errors, then the application's.
     *
     * @return list<ErrorCatalogSourceInterface>
     */
    public function errorSources(): iterable
    {
        return [...BuiltInErrorSources::for($this->types), ...$this->errorSources];
    }

    public function title(): string
    {
        return $this->title;
    }

    public function version(): string
    {
        return $this->version;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function contact(): ?Contact
    {
        return $this->contact;
    }

    public function license(): ?License
    {
        return $this->license;
    }

    public function servers(): array
    {
        return $this->servers;
    }

    public function jsonApiVersion(): string
    {
        return $this->jsonApiVersion;
    }

    public function tags(): array
    {
        return $this->tags;
    }

    public function securitySchemes(): array
    {
        return $this->securitySchemes;
    }

    public function defaultSecurity(): array
    {
        return $this->defaultSecurity;
    }

    public function externalDocs(): ?ExternalDocumentation
    {
        return $this->externalDocs;
    }

    public function types(): array
    {
        return $this->types;
    }

    public function atomicOperations(): ?AtomicOperationsMetadataInterface
    {
        return $this->atomicOperations;
    }

    public function profiles(): array
    {
        return $this->profiles;
    }
}
