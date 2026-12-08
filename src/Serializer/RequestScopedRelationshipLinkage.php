<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Serializer;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Serializer\RelationshipLinkageInterface;
use haddowg\JsonApi\Serializer\ToOneRelationshipLinkageInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Authorization\ViewableRows;
use haddowg\JsonApiLaravel\DataProvider\ComputedRelationValues;
use haddowg\JsonApiLaravel\DataProvider\IdentifiedMorphMembers;
use haddowg\JsonApiLaravel\DataProvider\IdentifiedMorphTargets;
use haddowg\JsonApiLaravel\DataProvider\ScopedToOneTargets;

/**
 * A stable, swappable holder for core's {@see RelationshipLinkageInterface} seam under the
 * Relationship Queries profile (the Laravel twin of the Symfony bundle's
 * `RequestScopedRelationshipLinkage`). Core consults the seam for every rendered to-many
 * relation to learn whether its linkage `data` is supplied out-of-band (the windowed page)
 * rather than read off the parent property — but the page is per request (it depends on the
 * profile's per-relationship sort/filter and the fetched parents), so the value behind the
 * seam must be swappable without rebuilding the memoized {@see \haddowg\JsonApi\Server\Server}.
 *
 * This holder is that indirection, mirroring {@see RequestScopedRelationshipPagination}: the
 * {@see \haddowg\JsonApiLaravel\Server\ServerFactory} threads it through core's
 * {@see \haddowg\JsonApi\Server\Server::withRelationshipLinkage()} once, and the
 * {@see \haddowg\JsonApiLaravel\Operation\CrudOperationHandler} swaps a
 * {@see WindowedRelationshipLinkage} backing in on each read whose request negotiated the
 * profile — and clears it (`null`) otherwise — so the render pass reads exactly the page
 * just windowed and never a previous request's. With no backing set it answers `null` for
 * every relation, so core reads linkage off the model (the profile-not-negotiated default).
 *
 * It carries a second backing, {@see scope()}: the members of every rendered to-many whose
 * related type is served by its own scoping provider, loaded through that provider by the
 * {@see \haddowg\JsonApiLaravel\DataProvider\RelatedIncludeBatcher}, and the relations it
 * batch-loaded for parents that are not Eloquent models. A windowed page wins over it, since
 * the window is itself fetched through the same provider.
 *
 * Every to-one target it hands core leaves out a related row the caller may not `view`
 * ({@see ViewableRows}), so it is missing from `data` and from `included`. A `MorphTo`
 * declared with `identifiedBy()` is never read off the parent here: it answers with the target
 * {@see IdentifiedMorphTargets} loaded for the parent, loading it when the pair names a guarded
 * type, or `null` so core renders the stored pair. A `MorphToMany` declared with
 * `identifiedBy()` answers with the members {@see IdentifiedMorphMembers} admitted or loaded for
 * the parent, or `null` so core renders its pairs. A to-many
 * shows exactly what its query returns; a related type the caller may not list is withheld
 * whole by the relation authorizer instead.
 *
 * The handler clears both (with the pagination and count holders) at the very start of EVERY
 * dispatch, so a long-lived worker reusing the singleton never inherits a prior message's
 * windowed linkage — the Laravel-side equivalent of the bundle's `kernel.reset`.
 */
final class RequestScopedRelationshipLinkage implements ToOneRelationshipLinkageInterface
{
    private ?RelationshipLinkageInterface $delegate = null;

    /**
     * @var list<RelationshipLinkageInterface>
     */
    private array $scoped = [];

    public function __construct(
        private readonly ScopedToOneTargets $toOne,
        private readonly ViewableRows $rows,
        private readonly IdentifiedMorphTargets $identified,
        private readonly IdentifiedMorphMembers $members,
        private readonly ComputedRelationValues $computed = new ComputedRelationValues(),
    ) {}

    /**
     * The members of every `MorphToMany` declared with `identifiedBy()` this read renders.
     */
    public function members(): IdentifiedMorphMembers
    {
        return $this->members;
    }

    /**
     * Starts an operation on `$server`, named `$serverName`: drops both backings and every
     * to-one answer.
     */
    public function bind(?Server $server, ?string $serverName = null): void
    {
        $this->delegate = null;
        $this->scoped = [];
        $this->toOne->bind($server);
        $this->identified->bind($server, $serverName);
        $this->members->bind($server);
        $this->rows->bind($server, $serverName);
        $this->computed->forget();
    }

    /**
     * Drops the computed relations' closure values, so the echo of a write reads what it left.
     */
    public function forgetComputed(): void
    {
        $this->computed->forget();
    }

    /**
     * Drops the scoped backing and every to-one answer before a render's preload, so a target a
     * write just changed is decided again and the preload walks what the render will show.
     */
    public function resetScope(): void
    {
        $this->scoped = [];
        $this->toOne->forget();
        $this->identified->forget();
        $this->members->forget();
        $this->rows->forget();
        $this->computed->forget();
    }

    /**
     * Loads to-one `$relation` on `$parents`, which are of `$type`, through the related type's
     * own provider in one batch, when that provider serves it ({@see ScopedToOneTargets::load()}).
     *
     * @param list<object> $parents
     */
    public function loadToOne(array $parents, string $type, RelationInterface $relation, JsonApiRequestInterface $request): void
    {
        $this->toOne->load($parents, $type, $relation, $request);
    }

    /**
     * The object to-one `$relation` renders on `$model`, for the to-one related endpoint.
     */
    public function toOneTargetFor(object $model, RelationInterface $relation, JsonApiRequestInterface $request): mixed
    {
        $permission = $this->rows->relationPermission($model, $relation);
        if ($permission === false) {
            return null;
        }

        $type = null;
        if (IdentifiedMorphTargets::identifies($relation)) {
            $this->identified->load([$model], $relation, $request);
            $target = $this->identified->linkageFor($model, $relation, $request)?->target;
            $type = $relation->storedIdentifier($model, $request)[0] ?? null;
        } else {
            $target = $this->toOne->targetFor($model, $relation, $request);
        }

        return $permission === null && \is_object($target) && !$this->rows->allows($target, $relation, $type) ? null : $target;
    }

    /**
     * Installs (or clears, with `null`) the windowed linkage backing for the read currently
     * being handled, so the render that follows reads this request's windowed relationship
     * linkage. The handler calls it on every read, so a read whose request did not negotiate
     * the profile clears any backing a prior request installed.
     */
    public function set(?RelationshipLinkageInterface $delegate): void
    {
        $this->delegate = $delegate;
    }

    /**
     * Installs (or clears, with `null`) the scoped-provider linkage for the read currently
     * being handled.
     */
    public function scope(?RelationshipLinkageInterface $scoped): void
    {
        $this->scoped = $scoped === null ? [] : [$scoped];
    }

    /**
     * Adds scoped-provider linkage for further parents of the same read (the members of a
     * windowed page, which are not the objects the include preload walked).
     */
    public function addScope(RelationshipLinkageInterface $scoped): void
    {
        $this->scoped[] = $scoped;
    }

    public function linkageForRelationship(
        mixed $model,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
    ): ?RelationshipLinkage {
        $linkage = $this->delegate?->linkageForRelationship($model, $relation, $request);

        // An identified MorphToMany answers with its admitted or loaded members, admitting them
        // when a type is scoped, so an unscoped one renders its pairs without a read.
        $linkage ??= $this->members->linkageFor($model, $relation, $request);

        foreach ($this->scoped as $scoped) {
            $linkage ??= $scoped->linkageForRelationship($model, $relation, $request);
        }

        return $linkage;
    }

    public function toOneLinkageForRelationship(
        mixed $model,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
    ): ?ToOneRelationshipLinkage {
        // A permission the relation declares replaces the target type's `view`.
        $permission = \is_object($model) ? $this->rows->relationPermission($model, $relation) : null;
        if ($permission === false) {
            return ToOneRelationshipLinkage::none();
        }

        $identified = IdentifiedMorphTargets::identifies($relation);
        $linkage = $this->suppliedToOne($model, $relation, $request, $identified);
        if ($permission === true) {
            return $linkage;
        }

        $target = $linkage !== null ? $linkage->target : match (true) {
            $identified => null,
            \is_object($model) => $this->computed->read($model, $relation, $request),
            default => $relation->readValue($model, $request),
        };
        // The pair names the target's type, which its object may not report.
        $type = $identified && \is_object($target) ? $relation->storedIdentifier($model, $request)[0] ?? null : null;

        return \is_object($target) && !$this->rows->allows($target, $relation, $type) ? ToOneRelationshipLinkage::none() : $linkage;
    }

    /**
     * The to-one target supplied for this request: a `relatedQuery` filter's exclusion first,
     * then an identified MorphTo's loaded target or the related type's scoping provider, then
     * the include batch's loaded target.
     */
    private function suppliedToOne(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request, bool $identified): ?ToOneRelationshipLinkage
    {
        $linkage = $this->delegate instanceof ToOneRelationshipLinkageInterface
            ? $this->delegate->toOneLinkageForRelationship($model, $relation, $request)
            : null;

        // An identified MorphTo answers with its loaded target, loading it when its type is
        // guarded, so an unguarded pair renders without a load.
        $linkage ??= $identified
            ? $this->identified->linkageFor($model, $relation, $request)
            : $this->toOne->linkageFor($model, $relation, $request);

        foreach ($this->scoped as $scoped) {
            if ($scoped instanceof ToOneRelationshipLinkageInterface) {
                $linkage ??= $scoped->toOneLinkageForRelationship($model, $relation, $request);
            }
        }

        return $linkage;
    }
}
