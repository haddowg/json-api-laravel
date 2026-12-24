<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Server;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany as BelongsToManyRelation;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\RelationHop;
use haddowg\JsonApi\Resource\Filter\ThroughPathResolver;
use haddowg\JsonApi\Resource\Filter\TraversesPath;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereGroup;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereMorph;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Filter\WhereThroughIn;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Resource\Through\PivotRowRelations;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\AmbiguousModelEncoder;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\BelongsToLeaf;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\InverseLinkRowRelation;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\ModelEncoders;
use haddowg\JsonApiLaravel\DataProvider\FilterPaths;
use haddowg\JsonApiLaravel\DataProvider\RelationCriteriaFactory;
use haddowg\JsonApiLaravel\Eloquent\ModelMapResolver;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo as EloquentMorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Resolves the traversal path of every filter a resource declares, and of every filter its
 * relations scope to their related type, at route registration and `jsonapi:optimize`, so a
 * path ending on a polymorphic relation, or a relationship-ending `WhereThrough` that can't
 * compare an id, fails the boot rather than the first request. A path ending on a model that
 * several types serve with different id encoders, where no type the declaration names
 * serves it, fails too, since nothing says which encoder decodes its values. A filter declared
 * with `->through()`, or an id filter keyed by a relation, resolves its path here too, a failure
 * naming the type that declares it. A filter family
 * resolves per request, so only what it returns is checked, when it is matched.
 */
final class FilterPathGuard
{
    /**
     * @param array<string, class-string<Model>>|null                      $modelByType the Eloquent model map, read from the container when not given
     * @param (\Closure(string): (class-string<Model>|false|null))|null $servedBy    the model of the Eloquent provider serving a type, `false` when another provider serves it, or `null` when that isn't known yet
     * @param PivotRowRelations|null                                     $pivotRows   the relations pivot rows hold, which a path going on past a `pivot` segment walks
     *
     * @throws \LogicException when a declared filter's path can't be resolved, or its encoder can't be settled
     */
    public static function check(SerializerResolverInterface $resolver, AbstractResource $resource, ?array $modelByType = null, ?\Closure $servedBy = null, ?PivotRowRelations $pivotRows = null): void
    {
        $paths = ThroughPathResolver::forResolver($resolver, $pivotRows);
        $fields = $resource->allFields();
        $type = $resource::$type;
        // Read only once a filter needs it, so a resource without one never resolves the map.
        $map = static function () use (&$modelByType): array {
            return $modelByType ??= self::modelMap();
        };
        $encoders = static fn(): ModelEncoders => new ModelEncoders($map(), static fn(string $served): ?IdEncoderInterface => self::encoderOf($resolver, $served));

        self::guardEncoders($encoders, $map, self::resolved($paths, $resource->allFilters(), $fields, $type, null, $type), $type, $type, FilterPaths::namedTypes($fields, $type), servedBy: $servedBy);

        foreach ($fields as $relation) {
            if (!$relation instanceof RelationInterface || $relation->allFilters() === []) {
                continue;
            }

            $relatedTypes = $relation->relatedTypes();
            if (\count($relatedTypes) !== 1 || !$resolver->hasSerializerFor($relatedTypes[0])) {
                continue;
            }

            $related = $resolver->serializerFor($relatedTypes[0]);
            if ($related instanceof AbstractResource) {
                self::refusePivotClash($resource, $relation, $related);
                if ($pivotRows !== null && $relation instanceof PivotRelationInterface) {
                    self::refuseUngatedPivotPaths($type, $relation, $relation->allFilters(), $pivotRows);
                }
                $relatedFields = $related->allFields();
                self::guardEncoders(
                    $encoders,
                    $map,
                    self::resolved($paths, $relation->allFilters(), $relatedFields, $type, new RelationHop($relation, $type, $relation->column() ?? $relation->name()), $relatedTypes[0]),
                    $type,
                    $relatedTypes[0],
                    FilterPaths::namedTypes($relatedFields, $relatedTypes[0], $type),
                    static fn(): ?Model => self::pivotModel($map()[$type] ?? null, $relation),
                    $servedBy,
                );
            }
        }
    }

    /**
     * `$filters` resolved against `$fields`, a failure naming `$type`, the type declaring them.
     *
     * @param list<FilterInterface>                                    $filters
     * @param iterable<FieldInterface> $fields
     *
     * @return list<FilterInterface>
     *
     * @throws \LogicException when a filter's path can't be resolved
     */
    private static function resolved(ThroughPathResolver $paths, array $filters, iterable $fields, string $type, ?RelationHop $under = null, string $runsOn = ''): array
    {
        try {
            return $paths->resolveAll($filters, $fields, $under, $runsOn);
        } catch (\LogicException $e) {
            throw new \LogicException(\sprintf('The JSON:API resource for type "%s" declares a filter that cannot run: %s', $type, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Refuses each traversal among `$filters`, groups searched, whose path ends past
     * `$model`'s relations on a `belongsTo` or its foreign key whose target model has no
     * settled encoder. A path core resolved to a declared relationship is named by it.
     *
     * @param \Closure(): ModelEncoders                       $encoders
     * @param \Closure(): array<string, class-string<Model>> $map
     * @param list<FilterInterface>                         $filters
     * @param string                                        $owner   the type whose filters these are, as messages name it
     * @param string                                        $runsOn  the type the filters run against, whose model the path starts from
     * @param list<string>                                  $named
     * @param (\Closure(): ?Model)|null                       $pivotModel the pivot model a `pivot.`-prefixed path starts from, for a pivot relation's filters
     * @param (\Closure(string): (class-string<Model>|false|null))|null $servedBy
     */
    private static function guardEncoders(\Closure $encoders, \Closure $map, array $filters, string $owner, string $runsOn, array $named, ?\Closure $pivotModel = null, ?\Closure $servedBy = null): void
    {
        foreach ($filters as $filter) {
            if ($filter instanceof WhereGroup) {
                self::guardEncoders($encoders, $map, $filter->children, $owner, $runsOn, $named, $pivotModel, $servedBy);

                continue;
            }

            if ($filter instanceof WhereMorph) {
                self::guardMorph($filter, $servedBy !== null ? $servedBy($runsOn) : ($map()[$runsOn] ?? null), $owner);

                continue;
            }

            if (!$filter instanceof TraversesPath) {
                continue;
            }

            // A path from the pivot row walks the pivot model, and one ending on a relation
            // compares the key of the model it reaches.
            $path = $filter->throughPath();
            if (\str_starts_with($path, RelationCriteriaFactory::PIVOT_PREFIX)) {
                $row = $pivotModel !== null ? $pivotModel() : null;
                $target = $row !== null ? self::leafTarget($row, \explode('.', \substr($path, \strlen(RelationCriteriaFactory::PIVOT_PREFIX))), true) : null;
            } else {
                if ($filter->resolvedPath()?->endsOnRelation() ?? false) {
                    continue;
                }

                $model = $map()[$runsOn] ?? null;
                $target = $model !== null ? self::leafTarget(new $model(), \explode('.', $path)) : null;
            }
            if ($target === null) {
                continue;
            }

            $candidates = $encoders()->ambiguity($target, $named);
            if ($candidates !== null) {
                throw new \LogicException(AmbiguousModelEncoder::forFilter($owner, $filter->key(), $filter->throughPath(), $target, $candidates));
            }
        }
    }

    /**
     * Refuses a resolved {@see WhereMorph} its provider can't compare: over a `MorphTo` that
     * neither a `morphTo` relation of the type's Eloquent model nor `identifiedByColumns()`
     * locates, or over a `MorphToMany` without `identifiedByRows()`. While the provider isn't
     * known, a `MorphTo` identified by a closure is left to the request.
     *
     * @param class-string<Model>|false|null $model the Eloquent model serving the type the filter runs against, `false` for another provider, `null` when unknown
     */
    private static function guardMorph(WhereMorph $filter, string|false|null $model, string $owner): void
    {
        $relation = $filter->resolvedTarget()?->relation;
        if ($relation instanceof MorphToMany && $relation->linkRowFields() !== null) {
            return;
        }

        if ($relation instanceof MorphTo) {
            if ($relation->identifierColumns() !== null) {
                return;
            }

            $method = $relation->column() ?? $relation->name();
            if ($model === null || (\is_string($model) && \method_exists($model, $method) && (new $model())->{$method}() instanceof EloquentMorphTo)) {
                return;
            }
        }

        throw new \LogicException(\sprintf(
            'The filter "%s" on JSON:API type "%s" is a WhereMorph over the relation "%s", which no provider can query: %s',
            $filter->key(),
            $owner,
            $filter->relation,
            $relation instanceof MorphToMany
                ? 'declare the MorphToMany with through() and identifiedByRows(), naming its link rows\' owner, type and id fields.'
                : 'define it as a morphTo relation on the model, or declare the MorphTo with identifiedByColumns(type: ..., id: ...). A closure from identifiedBy() can\'t be compared in a query.',
        ));
    }

    /**
     * The model the `belongsTo` at the end of `$segments` points at, walking `$model`'s
     * relation methods, or null when the path doesn't end on one.
     *
     * @param list<string> $segments
     * @param bool         $relationLeaf whether a leaf naming any relation compares the key of the model it reaches, as a path from the pivot row does
     *
     * @return class-string<Model>|null
     */
    private static function leafTarget(Model $model, array $segments, bool $relationLeaf = false): ?string
    {
        $leaf = \array_pop($segments);
        if ($leaf === null) {
            return null;
        }

        foreach ($segments as $segment) {
            if (!\method_exists($model, $segment)) {
                return null;
            }
            $relation = $model->{$segment}();
            if (!$relation instanceof Relation) {
                return null;
            }
            $model = $relation->getRelated();
        }

        if ($relationLeaf && \method_exists($model, $leaf)) {
            $relation = $model->{$leaf}();
            if ($relation instanceof Relation) {
                return $relation->getRelated()::class;
            }
        }

        $belongsTo = BelongsToLeaf::of($model, $leaf);

        return $belongsTo !== null ? $belongsTo->getRelated()::class : null;
    }

    /**
     * The pivot model `$relation` joins through, from a fresh `$parent`, or null when the
     * relation isn't a `belongsToMany` of that model. An inverse relation's is its link-row model.
     *
     * @param class-string<Model>|null $parent
     */
    private static function pivotModel(?string $parent, RelationInterface $relation): ?Model
    {
        if ($relation instanceof BelongsToManyRelation && ($rows = $relation->inverseLinkRows()) !== null) {
            return InverseLinkRowRelation::rowModel($rows);
        }

        if ($parent === null) {
            return null;
        }

        $model = new $parent();
        $method = $relation->column() ?? $relation->name();
        if (!\method_exists($model, $method)) {
            return null;
        }

        $belongsToMany = $model->{$method}();

        return $belongsToMany instanceof BelongsToMany ? $belongsToMany->newPivot() : null;
    }

    private static function encoderOf(SerializerResolverInterface $resolver, string $type): ?IdEncoderInterface
    {
        if (!$resolver->hasSerializerFor($type)) {
            return null;
        }

        $resource = $resolver->serializerFor($type);
        if (!$resource instanceof AbstractResource) {
            return null;
        }

        foreach ($resource->allFields() as $field) {
            if ($field instanceof Id) {
                return $field->encoder();
            }
        }

        return null;
    }

    /**
     * @return array<string, class-string<Model>>
     */
    private static function modelMap(): array
    {
        $container = Container::getInstance();

        return $container->bound(ModelMapResolver::class) ? $container->make(ModelMapResolver::class)->map() : [];
    }

    /**
     * Refuses a deprecated `pivot.`-prefixed `WhereThrough`, `WhereThroughIn`, `WhereHas` or
     * `WhereDoesntHave`, groups searched, whose path goes on from the pivot row through a
     * relation of the pivot model to a model no registered type serves, or several do: no
     * type's scope or gate could apply to the rows it reaches, as the `->through()` form
     * already refuses.
     *
     * @param list<FilterInterface> $filters
     *
     * @throws \LogicException naming the type, relation, filter and path
     */
    private static function refuseUngatedPivotPaths(string $type, PivotRelationInterface $relation, array $filters, PivotRowRelations $pivotRows): void
    {
        foreach ($filters as $filter) {
            if ($filter instanceof WhereGroup) {
                self::refuseUngatedPivotPaths($type, $relation, $filter->children, $pivotRows);

                continue;
            }
            $path = match (true) {
                $filter instanceof WhereHas, $filter instanceof WhereDoesntHave => $filter->relationship,
                $filter instanceof WhereThrough, $filter instanceof WhereThroughIn => $filter->path,
                default => '',
            };
            if (!\str_starts_with($path, RelationCriteriaFactory::PIVOT_PREFIX)) {
                continue;
            }

            try {
                $pivotRows->pivotRowRelation($relation, $type, \explode('.', $path)[1]);
            } catch (\LogicException $e) {
                throw new \LogicException(\sprintf(
                    'The JSON:API resource for type "%s" declares the filter "%s" of relation "%s", whose deprecated path "%s" goes on from the pivot row to a model no single registered type serves, so no type\'s read rules can apply to the rows it reaches. %s Register exactly one resource type for that model, or migrate the filter to a ->through() path that does not reach it.',
                    $type,
                    $filter->key(),
                    $relation->name(),
                    $path,
                    $e->getMessage(),
                ), 0, $e);
            }
        }
    }

    /**
     * Refuses a relation filter whose relationship or path starts at the pivot row when
     * the related type declares a relation stored as `pivot`, since `pivot.` would then name
     * either the row or that relation.
     *
     * @throws \LogicException naming the type, relation and filter
     */
    private static function refusePivotClash(AbstractResource $resource, RelationInterface $relation, AbstractResource $related): void
    {
        $clash = null;
        foreach ($related->allFields() as $field) {
            if ($field instanceof RelationInterface && $field->column() === 'pivot') {
                $clash = $field;

                break;
            }
        }
        if ($clash === null) {
            return;
        }

        foreach ($relation->allFilters() as $filter) {
            $target = match (true) {
                $filter instanceof WhereHas, $filter instanceof WhereDoesntHave => $filter->relationship,
                $filter instanceof WhereThrough, $filter instanceof WhereThroughIn => $filter->path,
                default => '',
            };
            if (!\str_starts_with($target, RelationCriteriaFactory::PIVOT_PREFIX)) {
                continue;
            }

            throw new \LogicException(\sprintf(
                'Relation "%s" of type "%s" declares filter "%s" on "%s", which starts at the pivot row, but its related type "%s" has a relation "%s" stored as "pivot", so the "pivot." prefix is ambiguous. Store that relation under another name.',
                $relation->name(),
                $resource::$type,
                $filter->key(),
                $target,
                $related::$type,
                $clash->name(),
            ));
        }
    }
}
