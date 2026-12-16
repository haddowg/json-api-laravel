<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Resource\Field\HookedRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApiLaravel\DataPersister\Eloquent\WrittenRelations;
use Illuminate\Database\Eloquent\Model;

/**
 * The reference Eloquent load-state predicate — the storage twin of the bundle's
 * `DoctrineRelationshipLoadState`. It answers, **without triggering a
 * load**, whether a relation's linkage is already in memory for a model, so a lazy
 * relation ({@see RelationInterface::emitsDataOnlyWhenLoaded()} — the per-type default:
 * a to-many, or a `HasOne`) can render links-only rather than force a lazy round-trip
 * just to emit identifiers.
 *
 * The answer is Eloquent's own {@see Model::relationLoaded()} — `true` exactly when the
 * relation has been {@see Model::setRelation()} onto the model (an eager load, or the
 * include batcher's write-back). This is why the include batcher's `setRelation`
 * write-back makes the load-state seam report loaded: the two are the same mechanism read
 * from both ends. It answers honestly for **every** cardinality — core
 * consults it only for a lazy relation (BelongsTo/MorphTo are eager and never asked), so a
 * uniform `relationLoaded()` is both correct and simpler than the Doctrine impl's
 * "to-one always loaded" special-case: an owner-side FK is already on the model, so its
 * to-one linkage never needs this predicate.
 *
 * The JSON:API relationship maps to its Eloquent relation method by the field's
 * {@see \haddowg\JsonApi\Resource\Field\FieldInterface::column()} `?? name()` (the backing
 * method name). A non-Eloquent model (an in-memory POPO reaching this predicate through a
 * mixed graph) is reported loaded, so the predicate never changes behaviour for a model it
 * cannot reason about — exactly as the standalone default (no predicate) treats every
 * relation as loaded.
 *
 * A relation computed by an `extractUsing()` closure, with no Eloquent relation method
 * behind it, is reported loaded too: the closure's result is all there is.
 *
 * The service provider binds it as {@see RelationshipLoadStateInterface} unless the
 * application bound one, and it reaches each server through core's
 * {@see \haddowg\JsonApi\Server\Server::withRelationshipLoadState()}.
 */
final class EloquentRelationshipLoadState implements RelationshipLoadStateInterface
{
    public function isRelationshipLoaded(mixed $model, RelationInterface $relation): bool
    {
        if (!$model instanceof Model) {
            return true;
        }

        $method = $relation->column() ?? $relation->name();

        // A closure's result with no Eloquent relation behind it is the relation's whole
        // value. Nothing loads it later, so it is as loaded as it gets.
        if ($relation instanceof HookedRelationInterface && $relation->extractsValue() && !$model->isRelation($method)) {
            return true;
        }

        // A write unsets the relation it stored, so its response reads the members back.
        return $model->relationLoaded($method) || WrittenRelations::has($model, $method);
    }
}
