<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\OpenApi\Metadata;

use haddowg\JsonApi\OpenApi\Metadata\DeclaresAlwaysCounted;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDeprecatedRelation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDetachmentRefusal;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDroppedFilterDefaults;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresFixedMembership;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresIdentifiedMembers;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresIdentifierMeta;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresLinkageResolution;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresMemberMoveRefusal;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresOpenRelationMeta;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresPolymorphicRelation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresQueriedMembers;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationDefaultSort;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationExampleId;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationUriFieldName;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationWriteDescription;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresWriteOnlyRelation;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Resource\Deprecatable;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\AdditionalProperties;
use haddowg\JsonApi\Resource\Field\DefaultSortedRelationInterface;
use haddowg\JsonApi\Resource\Field\DropsFilterDefaultsInterface;
use haddowg\JsonApi\Resource\Field\ExemplifiedRelationInterface;
use haddowg\JsonApi\Resource\Field\GuardsMembershipInterface;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\WriteDescribedRelationInterface;
use haddowg\JsonApiLaravel\DataProvider\IdentifiedMorphMembers;
use haddowg\JsonApiLaravel\DataProvider\Polymorphism;
use haddowg\JsonApiLaravel\OpenApi\PivotFields;

/**
 * Adapts a core {@see RelationInterface} (a resource's relation field) to the OpenAPI
 * {@see \haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface} the projector consumes.
 *
 * Most accessors delegate straight to the relation's own already-resolved facts
 * (endpoint exposure, mutation flags, includability, filters/sorts, the linkage example
 * id). The derived facts — the related-collection page {@see Schema}, whether that
 * paginator always counts, and the related-endpoint includable paths — are resolved by the {@see MetadataSource} (which has the
 * {@see \haddowg\JsonApi\Server\Server} fallback chain + the relation graph) and
 * passed in.
 */
final readonly class RelationMetadata implements DeclaresWriteOnlyRelation, DeclaresRelationUriFieldName, DeclaresRelationExampleId, DeclaresAlwaysCounted, DeclaresPolymorphicRelation, DeclaresIdentifiedMembers, DeclaresQueriedMembers, DeclaresDeprecatedRelation, DeclaresIdentifierMeta, DeclaresRelationDefaultSort, DeclaresFixedMembership, DeclaresDroppedFilterDefaults, DeclaresDetachmentRefusal, DeclaresMemberMoveRefusal, DeclaresLinkageResolution, DeclaresOpenRelationMeta, DeclaresRelationWriteDescription
{
    /**
     * @param list<string> $relatedIncludablePaths the related type's includable paths (resolved by the source)
     * @param bool         $ownerServesEndpoints   false when the owning type is related-only, so neither endpoint exists
     * @param \Closure(): bool|null $canRefuseDetachment whether the persister can refuse to leave a member without its required parent, read only when the projection asks; null answers yes
     * @param \Closure(): bool|null $canMissLinkage      whether linkage can name a related resource the data layer answers `404` for, read only when the projection asks; null answers yes
     * @param \Closure(): bool|null $canRefuseMemberMove whether a write can be refused for moving a member that may not change parent, read only when the projection asks; null answers no
     */
    public function __construct(
        private RelationInterface $relation,
        private ?Schema $pageSchema,
        private array $relatedIncludablePaths,
        private bool $alwaysCounts = false,
        private bool $ownerServesEndpoints = true,
        private ?\Closure $canRefuseDetachment = null,
        private ?\Closure $canMissLinkage = null,
        private ?\Closure $canRefuseMemberMove = null,
    ) {}

    /**
     * The relation definition this metadata describes.
     */
    public function relation(): RelationInterface
    {
        return $this->relation;
    }

    public function canRefuseDetachment(): bool
    {
        return $this->canRefuseDetachment === null || ($this->canRefuseDetachment)();
    }

    public function canMissLinkage(): bool
    {
        return $this->canMissLinkage === null || ($this->canMissLinkage)();
    }

    public function canRefuseMemberMove(): bool
    {
        return $this->canRefuseMemberMove !== null && ($this->canRefuseMemberMove)();
    }

    public function exampleId(): ?string
    {
        return $this->relation instanceof ExemplifiedRelationInterface ? $this->relation->exampleId() : null;
    }

    public function pivotAdditionalProperties(): ?AdditionalProperties
    {
        return $this->relation instanceof PivotRelationInterface ? $this->relation->pivotAdditionalProperties() : null;
    }

    public function identifierMetaAdditionalProperties(): ?AdditionalProperties
    {
        return $this->relation instanceof AbstractRelationValue ? $this->relation->identifierMetaAdditionalProperties() : null;
    }

    public function identifierMetaFields(): array
    {
        return $this->relation instanceof AbstractRelationValue ? $this->relation->identifierMetaFields() : [];
    }

    public function defaultSort(): array
    {
        return $this->relation instanceof DefaultSortedRelationInterface ? $this->relation->defaultSort() : [];
    }

    public function dropsAllFilterDefaults(): bool
    {
        return $this->relation instanceof DropsFilterDefaultsInterface && $this->relation->dropsAllFilterDefaults();
    }

    public function droppedFilterDefaults(): array
    {
        return $this->relation instanceof DropsFilterDefaultsInterface ? $this->relation->droppedFilterDefaults() : [];
    }

    public function alwaysCounts(): bool
    {
        return $this->alwaysCounts;
    }

    public function name(): string
    {
        return $this->relation->name();
    }

    public function uriFieldName(): string
    {
        return $this->relation instanceof AbstractRelationValue ? $this->relation->uriFieldName() : $this->relation->name();
    }

    public function relatedTypes(): array
    {
        return $this->relation->relatedTypes();
    }

    /**
     * A `MorphTo` or `MorphToMany` over one type is projected as a union, as it is served.
     */
    public function storesIdentifiers(): bool
    {
        return IdentifiedMorphMembers::identifies($this->relation);
    }

    public function isQueried(): bool
    {
        return IdentifiedMorphMembers::identifies($this->relation) && $this->relation->isQueried();
    }

    public function isPolymorphic(): bool
    {
        return Polymorphism::of($this->relation);
    }

    public function isWriteOnly(): bool
    {
        return $this->relation->isWriteOnly();
    }

    public function isDeprecated(): bool
    {
        return $this->relation instanceof Deprecatable && $this->relation->isDeprecated();
    }

    public function isToMany(): bool
    {
        return $this->relation->isToMany();
    }

    public function description(): ?string
    {
        return $this->relation->getDescription();
    }

    public function writeDescription(): ?string
    {
        return $this->relation instanceof WriteDescribedRelationInterface ? $this->relation->getWriteDescription() : null;
    }

    public function isIncludable(): bool
    {
        return $this->relation->isIncludable();
    }

    public function exposesRelatedEndpoint(): bool
    {
        return $this->ownerServesEndpoints && $this->relation->exposesRelatedEndpoint();
    }

    public function exposesRelationshipEndpoint(): bool
    {
        return $this->ownerServesEndpoints && $this->relation->exposesRelationshipEndpoint();
    }

    public function allowsReplace(): bool
    {
        return $this->relation->allowsReplace();
    }

    public function allowsAdd(): bool
    {
        return $this->relation->allowsAdd();
    }

    public function allowsRemove(): bool
    {
        return $this->relation->allowsRemove();
    }

    public function fixesMembership(): bool
    {
        return $this->relation instanceof GuardsMembershipInterface && $this->relation->fixesMembership();
    }

    public function isCountable(): bool
    {
        return $this->relation->isCountable();
    }

    public function securityRead(): string|bool|null
    {
        return $this->relation->securityRead();
    }

    public function securityMutate(): string|bool|null
    {
        return $this->relation->securityMutate();
    }

    public function pageSchema(): ?Schema
    {
        return $this->pageSchema;
    }

    public function filters(): array
    {
        return $this->relation->allFilters();
    }

    public function sorts(): array
    {
        // A belongsToMany's pivot fields contribute an auto-derived `?sort=<field>`
        // vocabulary on this relation's related/relationship endpoints. Surface them
        // here so the OpenAPI `sort` enum advertises them too — mirroring how the pivot
        // FILTERS, being author-declared in filters(), are already advertised. Empty for
        // a non-pivot relation.
        return [...$this->relation->sorts(), ...PivotFields::sortsFor($this->relation)];
    }

    public function relatedIncludablePaths(): array
    {
        return $this->relatedIncludablePaths;
    }

    public function pivotFields(): array
    {
        // A belongsToMany relation's declared pivot fields (real FieldInterface
        // definitions) — the source PivotFields::sortsFor() derives the pivot sort
        // vocabulary from the same set. Empty for any non-pivot relation, so the
        // projector types meta.pivot only where the runtime actually renders it.
        return PivotFields::declaredFor($this->relation);
    }
}
