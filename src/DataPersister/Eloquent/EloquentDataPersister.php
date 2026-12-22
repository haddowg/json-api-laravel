<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataPersister\Eloquent;

use haddowg\JsonApi\Collection\LinkRows\LinkRowWritePlan;
use haddowg\JsonApi\Exception\ClientGeneratedIdAlreadyExists;
use haddowg\JsonApi\Exception\FullReplacementProhibited;
use haddowg\JsonApi\Exception\RemovalProhibited;
use haddowg\JsonApi\Exception\ResourceNotFound;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\BelongsToMany as PivotRelation;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\HookedRelationInterface;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphColumns;
use haddowg\JsonApi\Resource\Field\MorphTo as MorphToField;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Positions;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Resource\Field\Time;
use haddowg\JsonApi\Resource\Field\Union;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApiLaravel\DataPersister\AbstractDataPersister;
use haddowg\JsonApiLaravel\DataPersister\DeclaresWriteRefusalsInterface;
use haddowg\JsonApiLaravel\DataPersister\DefersRelationshipWritesInterface;
use haddowg\JsonApiLaravel\DataPersister\IdentifiesInverseRelationInterface;
use haddowg\JsonApiLaravel\DataPersister\PositionColumn;
use haddowg\JsonApiLaravel\DataPersister\ReportsCurrentOwners;
use haddowg\JsonApiLaravel\DataPersister\SoftDeleteCapable;
use haddowg\JsonApiLaravel\DataPersister\TransactionalDataPersisterInterface;
use haddowg\JsonApiLaravel\DataPersister\WritesForeignKeysInterface;
use haddowg\JsonApiLaravel\DataPersister\WritesLinkRowsInterface;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\AlternateKeys;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\NaiveDateTimeStorage;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\StoredKey;
use haddowg\JsonApiLaravel\Server\IdEncoderResolver;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The reference Eloquent write persister: the storage twin of the
 * {@see \haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider} and the
 * Laravel analogue of the bundle's `DoctrineDataPersister`. One instance serves every
 * Eloquent-mapped type — constructed with the SAME `type → model class-string` map the
 * provider uses — so it registers at the lowest priority (`-128`), letting an application
 * persister at the default priority shadow it for the types it serves.
 *
 * The handler owns the lifecycle; this persister only maps + commits:
 *  - {@see instantiate()} → `new Model` (Eloquent needs no constructor-less trick — a
 *    model's constructor takes only an optional attributes array);
 *  - {@see create()} / {@see update()} → `$model->save()` (the hydrator has mutated the
 *    loaded instance in place via core's `Accessor`, which hits `__set`/`setAttribute` so
 *    casts + mutators run and `$guarded`/`$fillable` are bypassed — the JSON:API field
 *    declaration is the sole allow-list), then, in the same transaction, a save of each loaded
 *    to-one related model with unsaved changes, which is where an `on()` attribute writes
 *    (see {@see saveChangedToOneTargets()});
 *  - {@see delete()} → `$model->delete()`.
 *
 * Each write runs inside a `transaction()` on the model's own connection: a single write
 * is atomic on its own, but the wrap makes the rollback-on-throw boundary explicit and —
 * because Laravel nests an inner transaction as a savepoint — it composes cleanly under the
 * outer transaction the package opens around every write through
 * {@see TransactionalDataPersisterInterface}, a single write's or an atomic batch's.
 *
 * The segregated {@see TransactionalDataPersisterInterface} drives an Atomic Operations
 * batch: {@see beginTransaction()}/{@see commit()}/{@see rollback()} open, commit
 * and (guarded) roll back one transaction on the configured connection, inside which the
 * per-op writes above buffer as savepoints — non-durable until {@see commit()} yet
 * materialising each store-generated id immediately (`save()` sets it before its savepoint
 * releases), so a later batch operation can reference a just-created resource.
 *
 * An application may extend it to override {@see instantiate()} or {@see delete()} for the
 * types it registers the subclass for, keeping every other write and capability.
 */
class EloquentDataPersister extends AbstractDataPersister implements DeclaresWriteRefusalsInterface, DefersRelationshipWritesInterface, WritesLinkRowsInterface, TransactionalDataPersisterInterface, SoftDeleteCapable, ReportsCurrentOwners, IdentifiesInverseRelationInterface, WritesForeignKeysInterface
{
    /**
     * @var array<string, class-string<Model>>
     */
    private readonly array $modelByType;

    /**
     * Whether the one-time batch-connection invariant check has passed, so it runs at most
     * once per persister rather than on every transaction open.
     */
    private bool $connectionsVerified = false;

    /**
     * The connection's transaction level before each transaction this persister opened,
     * innermost last.
     *
     * @var list<int>
     */
    private array $openedAt = [];

    /**
     * How many link-row writes were held when each transaction this persister opened began,
     * innermost last, so a rollback forgets the ones it undoes.
     *
     * @var list<int>
     */
    private array $heldAt = [];

    /**
     * The link-row writes applied to the models and not yet written, in the order they were
     * made.
     *
     * @var list<\Closure(): void>
     */
    private array $held = [];

    /**
     * The id-encoder resolver linkage wire ids decode through — injected, or
     * resolved lazily from the container on first use so the hand-constructed reference
     * wiring (`new EloquentDataPersister($modelByType)`) keeps working.
     */
    private ?IdEncoderResolver $idEncoders;

    private bool $idEncodersResolved;

    private readonly AlternateKeys $keys;

    /**
     * @param array<string, class-string<Model>> $modelByType a `type → Eloquent model FQCN` map (the SAME map the read provider uses)
     * @param string|null                        $connection  the connection name the batch transaction controls run on (null = the default connection); the per-op writes use each model's own connection
     * @param IdEncoderResolver|null             $idEncoders  resolves a related type's id encoder (linkage decode); null resolves it lazily from the container
     */
    public function __construct(array $modelByType, private readonly ?string $connection = null, ?IdEncoderResolver $idEncoders = null)
    {
        $this->modelByType = $modelByType;
        $this->idEncoders = $idEncoders;
        $this->idEncodersResolved = $idEncoders !== null;
        $this->keys = new AlternateKeys(
            $modelByType,
            fn(string $type): ?AbstractResource => $this->idEncoders()?->resourceFor($type),
            $this->encoderFor(...),
        );
    }

    public function supports(string $type): bool
    {
        return isset($this->modelByType[$type]);
    }

    public function instantiate(string $type): object
    {
        $class = $this->modelByType[$type] ?? throw new \LogicException(\sprintf(
            'The %s cannot instantiate the unmapped type "%s"; supports() gates this, so it is a wiring fault.',
            self::class,
            $type,
        ));

        return new $class();
    }

    public function create(string $type, object $entity): object
    {
        \assert($entity instanceof Model);

        // A client-supplied key that already exists is a `409`
        // CLIENT_GENERATED_ID_ALREADY_EXISTS (core defines the exception; the write layer
        // enforces it) rather than an unhandled duplicate-PK `QueryException` (`500`). A
        // server-generated create carries no key yet (`getKey()` is null), so it never
        // trips this — matching the in-memory witness's existence check. A model a before
        // hook already saved exists under its own key, so its row is no conflict.
        // A type whose Id reads an alternate key takes its client id there.
        $alternate = $this->keys->column($type);
        $key = $alternate !== null ? $entity->getAttribute($alternate) : $entity->getKey();
        if ($key !== null && !$entity->exists && $this->keyIsTaken($entity, $key, $alternate, false)) {
            throw new ClientGeneratedIdAlreadyExists(\is_scalar($key) ? (string) $key : '');
        }

        try {
            $entity->getConnection()->transaction(function () use ($entity): void {
                $entity->save();
                $this->saveChangedToOneTargets($entity);
                $this->writeHeld();
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent create can take the key between the check above and the insert. An
            // entity that exists was inserted, so the violation came from a later save.
            if ($key !== null && !$entity->exists && $this->keyIsTaken($entity, $key, $alternate)) {
                throw new ClientGeneratedIdAlreadyExists(\is_scalar($key) ? (string) $key : '');
            }

            throw $exception;
        }

        return $entity;
    }

    /**
     * Whether a row holds `$key` in its primary key, or in `$alternate` when the type's `Id`
     * reads that alternate key. After an insert under it violated a unique constraint, inside
     * a transaction a database such as PostgreSQL refuses the lookup, and then the violation
     * stands as it is.
     */
    private function keyIsTaken(Model $entity, mixed $key, ?string $alternate, bool $afterViolation = true): bool
    {
        $query = $entity->newQueryWithoutScopes();
        if ($alternate !== null) {
            // An alternate key matches a uuid-shaped value in either case.
            $query->whereIn($entity->qualifyColumn($alternate), StoredIdForms::forms(null, [StoredKey::of($entity, $alternate, $key)]));
        } else {
            $query->whereKey($key);
        }
        if (!$afterViolation) {
            return $query->exists();
        }

        try {
            return $query->exists();
        } catch (QueryException) {
            return false;
        }
    }

    public function update(string $type, object $entity): object
    {
        \assert($entity instanceof Model);

        $entity->getConnection()->transaction(function () use ($entity): void {
            $entity->save();
            $this->saveChangedToOneTargets($entity);
            $this->writeHeld();
        });

        return $entity;
    }

    /**
     * Writes the link-row passes held since the last write, in one transaction.
     */
    public function writeDeferred(): void
    {
        if ($this->held !== []) {
            $this->connection()->transaction(fn() => $this->writeHeld());
        }
    }

    private function writeHeld(): void
    {
        $held = $this->held;
        $this->held = [];
        foreach ($held as $write) {
            $write();
        }
    }

    public function delete(string $type, object $entity): void
    {
        \assert($entity instanceof Model);

        $entity->getConnection()->transaction(static function () use ($entity): void {
            $entity->delete();
        });
    }

    /**
     * Restores a soft-deleted model — `$model->restore()` clears the tombstone — inside a
     * transaction on the model's own connection (the {@see SoftDeleteCapable} seam the
     * synthesized `restore` action commits through). The model uses Laravel's `SoftDeletes`
     * trait (the resource opted into soft deletes), so `restore()` is present.
     */
    public function restore(string $type, object $entity): object
    {
        \assert($entity instanceof Model && \method_exists($entity, 'restore'));

        $entity->getConnection()->transaction(static function () use ($entity): void {
            $entity->restore();
        });

        return $entity;
    }

    /**
     * Permanently removes a model — `$model->forceDelete()` bypasses the soft-delete tombstone —
     * inside a transaction on the model's own connection (the {@see SoftDeleteCapable} seam the
     * synthesized `force-delete` action commits through). The ordinary {@see delete()} above
     * stays a recoverable soft delete; this is the only permanent-removal path.
     */
    public function forceDelete(string $type, object $entity): void
    {
        \assert($entity instanceof Model);

        $entity->getConnection()->transaction(static function () use ($entity): void {
            $entity->forceDelete();
        });
    }

    /**
     * Applies a relationship-endpoint (or embedded) mutation to the parent, resolving the
     * linkage ids to related models and driving Eloquent's relation API by the relation's
     * storage mechanism — the reference analogue of the bundle's Doctrine
     * `mutateRelationship`. The Eloquent relation method is `column() ?? name()` (the SAME
     * resolution the read provider uses), and the returned relation object's class selects
     * the strategy:
     *  - a {@see BelongsTo} (incl. its polymorphic {@see MorphTo} subclass) is an owner-side
     *    FK on the parent row: {@see BelongsTo::associate()} a resolved member (setting the
     *    FK, and the morph `*_type` for a MorphTo) or {@see BelongsTo::dissociate()} on an
     *    empty (clearing) linkage, then `$parent->save()`;
     *  - a {@see HasOneOrMany} (incl. {@see \Illuminate\Database\Eloquent\Relations\MorphOne}/
     *    {@see \Illuminate\Database\Eloquent\Relations\MorphMany}) is an inverse FK on the
     *    related rows: a Replace re-parents the incoming members (sets their FK) and orphans
     *    the dropped ones (nulls their FK), an Add sets the FK on the incoming, a Remove nulls
     *    it on the incoming;
     *  - a {@see BelongsToMany} (incl. {@see \Illuminate\Database\Eloquent\Relations\MorphToMany})
     *    is a join table: Replace `sync()`s, Add `syncWithoutDetaching()`s, Remove `detach()`s
     *    the incoming ids (the writable-pivot payload is a further, pivot-machinery, feature —
     *    this arm attaches the bare join rows).
     *
     * `$flush === true` (a relationship endpoint) wraps the apply in a transaction on the
     * parent's connection; `$flush === false` (a whole-resource write embedding the
     * relationship) runs it inline under the outer create/update transaction, which owns the
     * single commit.
     */
    /**
     * Whether a write to `$relation` of `$type` can be refused because a member it leaves
     * can't be orphaned, as {@see orphan()} refuses: an inverse foreign key
     * ({@see HasOneOrMany}) whose column is NOT NULL. A schema it can't read may refuse. A
     * relation this persister never writes through that check, an identified `MorphToMany`
     * or one with a `fillUsing()` hook, can't be refused.
     */
    public function canRefuseDetachment(string $type, RelationInterface $relation): bool
    {
        if (($relation instanceof MorphToMany && $relation->storesIdentifiers())
            || ($relation instanceof HookedRelationInterface && $relation->fillsValue())) {
            return false;
        }

        try {
            $eloquentRelation = $this->inverseForeignKey($type, $relation);
            if ($eloquentRelation === null) {
                return false;
            }

            $related = $eloquentRelation->getRelated();
            $foreignKey = $eloquentRelation->getForeignKeyName();
            foreach ($related->getConnection()->getSchemaBuilder()->getColumns($related->getTable()) as $column) {
                if (($column['name'] ?? null) === $foreignKey) {
                    return ($column['nullable'] ?? true) !== true;
                }
            }
        } catch (\Throwable) {
            return true;
        }

        return true;
    }

    /**
     * A foreign key is required when its column is NOT NULL: a field's own column, or the
     * foreign key column of a to-one's `BelongsTo`. A schema it can't read requires it.
     */
    public function requiresForeignKey(string $relatedType, ForeignKey $foreignKey): bool
    {
        try {
            $related = $this->modelFor($relatedType);
            $column = $this->foreignKeyAttribute($related, $foreignKey);
            foreach ($related->getConnection()->getSchemaBuilder()->getColumns($related->getTable()) as $schemaColumn) {
                if (($schemaColumn['name'] ?? null) === $column) {
                    return ($schemaColumn['nullable'] ?? true) !== true;
                }
            }
        } catch (\Throwable) {
            return true;
        }

        return true;
    }

    /**
     * Sets the foreign key on each joining row and clears it on each leaving one, saving each:
     * a to-one's `BelongsTo` associates the parent, or takes its key when the parent is no
     * model, and a field takes the parent's key.
     */
    public function writeForeignKey(string $relatedType, ForeignKey $foreignKey, object $parent, mixed $parentKey, array $attach, array $detach): void
    {
        $related = $this->modelFor($relatedType);
        $column = $this->foreignKeyAttribute($related, $foreignKey);
        $morph = $foreignKey->morphColumns();
        $morphTo = $morph === null && $foreignKey->isRelation() ? EloquentDataProvider::belongsToOf($related, $foreignKey->column) : null;
        $typeColumn = $morph !== null ? $morph->type : ($morphTo instanceof MorphTo ? $morphTo->getMorphType() : null);

        foreach ($detach as $row) {
            if ($row instanceof Model) {
                $this->orphan($row, $column, $typeColumn, new FullReplacementProhibited($foreignKey->name));
            }
        }

        foreach ($attach as $row) {
            if (!$row instanceof Model) {
                continue;
            }

            // The type field of a polymorphic foreign key is set already; the id takes the key.
            $belongsTo = $foreignKey->isRelation() && $morph === null ? EloquentDataProvider::belongsToOf($row, $foreignKey->column) : null;
            if ($belongsTo !== null && $parent instanceof Model) {
                $belongsTo->associate($parent);
            } else {
                $row->setAttribute($column, $this->foreignKeyOf($parent, $parentKey));
            }
            $row->save();
        }
    }

    /**
     * The key a foreign key holds for `$parent`: its primary key when it is a model whose
     * type's `Id` reads an alternate key, since `$parentKey` arrives as the value that `Id`
     * reads, and `$parentKey` otherwise.
     */
    private function foreignKeyOf(object $parent, mixed $parentKey): mixed
    {
        if (!$parent instanceof Model) {
            return $parentKey;
        }

        foreach (\array_keys($this->modelByType, $parent::class, true) as $type) {
            if ($this->keys->column((string) $type) !== null) {
                return StoredKey::keyOf($parent);
            }
        }

        return $parentKey;
    }

    /**
     * The attribute a row of `$related` holds the foreign key under: a field's own column, or
     * the foreign key of a to-one's `BelongsTo`.
     *
     * @throws \LogicException when a to-one foreign key names no `BelongsTo` of the model
     */
    private function foreignKeyAttribute(Model $related, ForeignKey $foreignKey): string
    {
        $morph = $foreignKey->morphColumns();
        if ($morph !== null) {
            return $morph->id;
        }
        if (!$foreignKey->isRelation()) {
            return $foreignKey->column;
        }

        return EloquentDataProvider::belongsToOf($related, $foreignKey->column)?->getForeignKeyName()
            ?? throw new \LogicException(\sprintf('The foreign key "%s" is a to-one relation, but %s has no BelongsTo method "%s" to write it through.', $foreignKey->name, $related::class, $foreignKey->column));
    }

    /**
     * A fresh instance of the model mapped for `$type`.
     */
    private function modelFor(string $type): Model
    {
        $class = $this->modelByType[$type]
            ?? throw new \LogicException(\sprintf('No Eloquent model is mapped for JSON:API type "%s".', $type));

        return new $class();
    }

    /**
     * Whether {@see currentOwners()} can report a member another parent holds for
     * `$relation` of `$type`: an inverse foreign key ({@see HasOneOrMany}).
     */
    public function canMoveMembers(string $type, RelationInterface $relation): bool
    {
        try {
            return $this->inverseForeignKey($type, $relation) !== null;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * The candidate whose `belongsTo` on the related model uses the foreign key the
     * parent's `hasMany` or `hasOne` reads its rows by.
     */
    public function inverseOf(string $type, RelationInterface $relation, string $relatedType, array $candidates): ?RelationInterface
    {
        $relatedClass = $this->modelByType[$relatedType] ?? null;
        try {
            $foreignKey = $this->inverseForeignKey($type, $relation)?->getForeignKeyName();
        } catch (\Throwable) {
            return null;
        }
        if ($foreignKey === null || $relatedClass === null) {
            return null;
        }

        $related = new $relatedClass();
        foreach ($candidates as $candidate) {
            $method = $candidate->column() ?? $candidate->name();
            if (!\method_exists($related, $method)) {
                continue;
            }
            $owner = $related->{$method}();
            if ($owner instanceof BelongsTo && $owner->getForeignKeyName() === $foreignKey) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The Eloquent relation behind `$relation` of `$type` when it is an inverse foreign key.
     *
     * @return HasOneOrMany<Model, Model, mixed>|null
     */
    private function inverseForeignKey(string $type, RelationInterface $relation): ?HasOneOrMany
    {
        $class = $this->modelByType[$type] ?? null;
        if ($class === null) {
            return null;
        }

        $model = new $class();
        $method = $relation->column() ?? $relation->name();
        if (!\method_exists($model, $method)) {
            return null;
        }
        $eloquentRelation = $model->{$method}();

        return $eloquentRelation instanceof HasOneOrMany ? $eloquentRelation : null;
    }

    /**
     * Whether linkage naming a related resource can be refused with a `404`: a related
     * type whose ids pass an encoder, are read from an alternate key, or whose key is an
     * integer, can be sent one that names
     * no row ({@see decodeLinkageId()}), and one whose model has global scopes may hide the
     * row ({@see assertUnscoped()}).
     *
     * The relation-only form, `canMissLinkage($relation)`, still works: it is deprecated
     * since 2.28 and removed in the next major.
     */
    public function canMissLinkage(string|RelationInterface $type, ?RelationInterface $relation = null): bool
    {
        if ($type instanceof RelationInterface) {
            if ($relation !== null) {
                throw new \InvalidArgumentException(\sprintf('%s() takes one relation, after the type.', __METHOD__));
            }
            $relation = $type;
        } elseif ($relation === null) {
            throw new \InvalidArgumentException(\sprintf('%s() takes the relation after the type "%s".', __METHOD__, $type));
        }

        foreach ($relation->relatedTypes() as $relatedType) {
            $class = $this->modelByType[$relatedType] ?? null;
            if ($class === null || $this->encoderFor($relatedType) !== null || $this->keys->column($relatedType) !== null || $this->hasIntegerKey($relatedType) || (new $class())->getGlobalScopes() !== []) {
                return true;
            }
        }

        return false;
    }

    public function mutateRelationship(
        string $type,
        object $entity,
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        bool $flush = true,
    ): object {
        \assert($entity instanceof Model);

        $method = $relation->column() ?? $relation->name();
        // A MorphTo identified by columns, with no Eloquent relation behind it, writes them.
        $columns = $relation instanceof MorphToField ? $relation->identifierColumns() : null;
        if ($columns !== null && !\method_exists($entity, $method)) {
            $this->writeMorphColumns($entity, $columns, $relation, $linkage);
            $this->hold($entity, [static function () use ($entity): void {
                $entity->save();
            }], $flush);

            return $entity;
        }
        $eloquentRelation = $entity->{$method}();
        \assert($eloquentRelation instanceof Relation);

        // Each mutation changes the models and returns the statements that store the change, in
        // the order they must run; a to-one on the parent's own row is stored by its save.
        $writes = match (true) {
            // MorphTo extends BelongsTo, MorphToMany extends BelongsToMany, and
            // MorphOne/MorphMany extend HasOneOrMany, so each instanceof also matches its
            // polymorphic subclass — the member-model resolution below reads each
            // linkage's own type, so a morph member resolves to the right class.
            $eloquentRelation instanceof BelongsTo => $this->mutateBelongsTo($entity, $eloquentRelation, $relation, $linkage),
            $eloquentRelation instanceof BelongsToMany => $this->mutateBelongsToMany($entity, $method, $eloquentRelation, $relation, $linkage, $mode),
            $eloquentRelation instanceof HasOneOrMany => $this->mutateHasOneOrMany($entity, $method, $eloquentRelation, $relation, $linkage, $mode),
            default => throw new \LogicException(\sprintf(
                'The "%s" relation resolves to an unsupported Eloquent relation type %s for mutation.',
                $relation->name(),
                $eloquentRelation::class,
            )),
        };

        // Once stored, the relation reads again from storage, pivot values included.
        if (!$eloquentRelation instanceof BelongsTo) {
            $writes[] = static function () use ($entity, $method): void {
                $entity->unsetRelation($method);
                WrittenRelations::mark($entity, $method);
            };
        }

        $this->hold($entity, $writes, $flush);

        return $entity;
    }

    /**
     * Holds `$writes` until the write's before hooks have run, or with `$flush` runs them now in
     * a transaction.
     *
     * @param list<\Closure(): void> $writes
     */
    private function hold(Model $parent, array $writes, bool $flush): void
    {
        if (!$flush) {
            \array_push($this->held, ...$writes);

            return;
        }

        if ($writes !== []) {
            $parent->getConnection()->transaction(static function () use ($writes): void {
                foreach ($writes as $write) {
                    $write();
                }
            });
        }
    }

    /**
     * Holds a write the handler makes outside the persister, such as a foreign key another
     * type's persister writes, so it runs with this persister's held writes, in order.
     */
    public function defer(\Closure $write): void
    {
        $this->held[] = $write;
    }

    /**
     * Opens a transaction on the configured connection, keeping the level it opened at so
     * {@see rollback()} can close every level opened inside this one as well.
     */
    public function beginTransaction(): void
    {
        $this->assertModelsShareTheBatchConnection();
        $connection = $this->connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();
        $this->openedAt[] = $level;
        $this->heldAt[] = \count($this->held);
    }

    /**
     * Commits one level. A transaction a lifecycle listener opened inside this one and has
     * not closed yet stays open: the listener's own commit closes the outermost level.
     */
    public function commit(): void
    {
        $this->forgetClosedLevels();
        if (\count($this->held) > (\end($this->heldAt) ?: 0)) {
            throw new \LogicException('Relationship writes held during the write were never written: call writeDeferred() before the transaction commits.');
        }
        $this->connection()->commit();
        \array_pop($this->openedAt);
        \array_pop($this->heldAt);
    }

    /**
     * Rolls back every level the connection opened since the matching
     * {@see beginTransaction()}, including one a listener opened inside it and left open, so
     * the connection is never left mid-transaction for the next request a worker serves.
     * Guarded, mirroring the Doctrine reference: nothing is issued when no transaction is
     * open, so a rollback after a failed begin or commit is a safe no-op.
     */
    public function rollback(): void
    {
        $this->forgetClosedLevels();
        $level = \array_pop($this->openedAt) ?? 0;
        // The rolled-back writes' link rows are never written.
        $this->held = \array_slice($this->held, 0, \array_pop($this->heldAt) ?? 0);
        $connection = $this->connection();
        while ($connection->transactionLevel() > $level) {
            $connection->rollBack();
        }
    }

    /**
     * Drops the levels the connection has already closed, when code outside the persister
     * committed or rolled back the transaction it opened.
     */
    private function forgetClosedLevels(): void
    {
        $current = $this->connection()->transactionLevel();
        while ($this->openedAt !== [] && \end($this->openedAt) >= $current) {
            \array_pop($this->openedAt);
            \array_pop($this->heldAt);
        }
    }

    /**
     * Saves every model reachable from `$model` through loaded to-one relations that exists and
     * has unsaved changes.
     *
     * A write through an `on()` attribute lands on a related model the parent holds as a loaded
     * relation: core reads each hop through the relation, and Eloquent caches it there.
     * `$model->save()` writes only the parent's row. Walking the loaded to-one relations reaches
     * the last hop of a multi-hop chain, and the dirty check keeps a hop the write left alone
     * from issuing a query or firing model events. Loaded to-many collections are skipped, since
     * no `on()` chain crosses one, and so is a model that doesn't exist yet, since a flattened
     * write never creates its target. `push()` would save every loaded relation, collections
     * and clean models included.
     *
     * @param array<int, true> $seen the models already walked, by object id
     */
    private function saveChangedToOneTargets(Model $model, array &$seen = []): void
    {
        $seen[\spl_object_id($model)] = true;

        foreach ($model->getRelations() as $related) {
            if (!$related instanceof Model || isset($seen[\spl_object_id($related)])) {
                continue;
            }

            if ($related->exists && $related->isDirty()) {
                $related->save();
            }

            $this->saveChangedToOneTargets($related, $seen);
        }
    }

    /**
     * Owner-side to-one FK on the parent row (a {@see BelongsTo} or its polymorphic
     * {@see MorphTo}): associate a resolved member (setting the FK, and the morph `*_type`),
     * or dissociate on an empty (clearing) linkage, then persist the parent.
     *
     * When `$flush` is false the owner FK is set on the parent instance but the parent is
     * NOT saved — the association is embedded in a whole-resource write, so the subsequent
     * create()/update() owns the single commit (and a not-yet-persisted create target,
     * whose other NOT-NULL columns are still un-hydrated, is never inserted mid-association).
     *
     * @param BelongsTo<Model, Model> $eloquentRelation
     */
    /**
     * @param BelongsTo<Model, Model> $eloquentRelation
     *
     * @return list<\Closure(): void>
     */
    private function mutateBelongsTo(Model $parent, BelongsTo $eloquentRelation, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage): array
    {
        $identifier = $linkage instanceof ToOneRelationship ? $linkage->resourceIdentifier : null;

        if ($identifier === null || $identifier->id === null) {
            $eloquentRelation->dissociate();
        } else {
            $eloquentRelation->associate($this->referenceFor($relation, $identifier));
        }

        // The key is on the parent's own row, which an update saves anyway; the save here
        // stores it on the relationship endpoint.
        return [static function () use ($parent): void {
            $parent->save();
        }];
    }

    /**
     * Points a `MorphTo` declared with `identifiedByColumns()` at its linkage by writing the two
     * columns: the type column takes the value naming the target's type, and the id column the
     * target's key as its row stores it, or its wire id when the target's type declares an id
     * encoder, since a storage key such as 16 raw bytes doesn't belong in a text column. Empty
     * linkage clears both.
     *
     * @throws ResourceNotFound when no row of the target's type holds the id
     */
    private function writeMorphColumns(Model $parent, MorphColumns $columns, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage): void
    {
        $identifier = $linkage instanceof ToOneRelationship ? $linkage->resourceIdentifier : null;
        if ($identifier === null || $identifier->id === null) {
            $parent->setAttribute($columns->type, null);
            $parent->setAttribute($columns->id, null);
        } else {
            $relatedType = $this->relatedType($relation, $identifier);
            $target = $this->findRelated($relation, $identifier) ?? throw new ResourceNotFound();
            $parent->setAttribute($columns->type, $columns->storedValueFor($relatedType));
            $encoder = $this->encoderFor($relatedType);
            $alternate = $this->keys->column($relatedType);
            $parent->setAttribute($columns->id, match (true) {
                // The pair holds the primary key unless the relation stores alternate keys.
                $alternate !== null && $relation instanceof MorphToField && $relation->storesAlternateKeys() => StoredKey::on($target, $alternate),
                $alternate !== null => StoredKey::keyOf($target),
                $encoder !== null => $encoder->encode(StoredKey::keyOf($target)),
                default => StoredKey::keyOf($target),
            });
        }

    }

    /**
     * Inverse FK on the related rows (a {@see HasOneOrMany} — {@see \Illuminate\Database\Eloquent\Relations\HasOne}/
     * {@see \Illuminate\Database\Eloquent\Relations\HasMany} and their morph variants): a
     * Replace re-parents the incoming members and orphans the dropped ones (nulling their
     * FK), an Add sets the FK on the incoming, a Remove nulls it on the incoming.
     *
     * The members take their new foreign keys on the models, and the parent holds them as the
     * loaded relation; the saves are returned to run later, the orphans first.
     *
     * @param HasOneOrMany<Model, Model, mixed> $eloquentRelation
     *
     * @return list<\Closure(): void>
     */
    private function mutateHasOneOrMany(Model $parent, string $method, HasOneOrMany $eloquentRelation, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage, Mode $mode): array
    {
        $foreignKey = $eloquentRelation->getForeignKeyName();
        // A polymorphic inverse FK (MorphOne/MorphMany) also carries a `*_type` discriminator on
        // the related row; orphaning must null it alongside the FK, or the orphaned row keeps a
        // dangling type pointing at the former parent's class.
        $morphType = $eloquentRelation instanceof MorphOneOrMany ? $eloquentRelation->getMorphType() : null;
        $incoming = $this->incomingModels($relation, $linkage);
        $writes = [];

        // A to-one inverse FK (HasOne): orphan the current holder, then adopt the incoming.
        if ($linkage instanceof ToOneRelationship) {
            $current = $eloquentRelation->getResults();
            if ($current instanceof Model) {
                $writes[] = $this->orphanLater($current, $foreignKey, $morphType, $linkage->isEmpty()
                    ? new RemovalProhibited($relation->name())
                    : new FullReplacementProhibited($relation->name()));
            }
            foreach ($incoming as $member) {
                $writes[] = $this->adopt($eloquentRelation, $member);
            }
            $parent->setRelation($method, $incoming[0] ?? null);

            return $writes;
        }

        $current = [];
        foreach ($eloquentRelation->get() as $row) {
            \assert($row instanceof Model);
            $current[$this->key($row)] = $row;
        }

        // Removing a row that is not a member (another parent's, or nobody's) is a no-op.
        if ($mode === Mode::Remove) {
            foreach ($incoming as $member) {
                if ($this->isMemberOf($eloquentRelation, $member)) {
                    $writes[] = $this->orphanLater($member, $foreignKey, $morphType, new RemovalProhibited($relation->name()));
                    unset($current[$this->key($member)]);
                }
            }
            $parent->setRelation($method, $parent->newCollection(\array_values($current)));

            return $writes;
        }

        $position = PositionColumn::of($relation, $this->idEncoders());
        if ($position !== null) {
            return $this->mutatePositionedHasMany($parent, $method, $eloquentRelation, $relation, $current, $incoming, $mode, $position, $foreignKey, $morphType);
        }

        // A full Replace orphans the current members not in the incoming set (an FK-move):
        // null their FK before the incoming are re-parented below.
        $members = [];
        $keep = [];
        foreach ($incoming as $member) {
            $keep[$this->key($member)] = true;
        }
        foreach ($current as $key => $row) {
            if (!isset($keep[$key])) {
                if ($mode === Mode::Replace) {
                    $writes[] = $this->orphanLater($row, $foreignKey, $morphType, new FullReplacementProhibited($relation->name()));
                } else {
                    $members[$key] = $row;
                }
            }
        }

        foreach ($incoming as $member) {
            $writes[] = $this->adopt($eloquentRelation, $member);
            $members[$this->key($member)] = $member;
        }
        $parent->setRelation($method, $parent->newCollection(\array_values($members)));

        return $writes;
    }

    /**
     * Points `$member` at the relation's parent on the model, and returns the save that stores it.
     *
     * @param HasOneOrMany<Model, Model, mixed> $eloquentRelation
     *
     * @return \Closure(): void
     */
    private function adopt(HasOneOrMany $eloquentRelation, Model $member): \Closure
    {
        $member->setAttribute($eloquentRelation->getForeignKeyName(), $eloquentRelation->getParentKey());
        if ($eloquentRelation instanceof MorphOneOrMany) {
            $member->setAttribute($eloquentRelation->getMorphType(), $eloquentRelation->getMorphClass());
        }

        return static function () use ($eloquentRelation, $member): void {
            $eloquentRelation->save($member);
        };
    }

    /**
     * Clears `$member`'s foreign key on the model, and returns the save that stores it, which
     * refuses with `$refusal` when storage won't hold the cleared key ({@see orphan()}).
     *
     * @return \Closure(): void
     */
    private function orphanLater(Model $member, string $foreignKey, ?string $morphType, RemovalProhibited|FullReplacementProhibited $refusal): \Closure
    {
        $member->setAttribute($foreignKey, null);
        if ($morphType !== null) {
            $member->setAttribute($morphType, null);
        }

        return function () use ($member, $foreignKey, $morphType, $refusal): void {
            $this->orphan($member, $foreignKey, $morphType, $refusal);
        };
    }

    /**
     * Applies a declared `MorphToMany`'s link rows from core's plan to the parent's loaded
     * rows: each deleted row leaves the relation, each kept row takes its final position and
     * pivot values, and each new row of the `through()` model joins it with its owner
     * associated and its values in storage form. An open pivot's extra members go to its
     * entry's fill hook with the row.
     *
     * Nothing is saved until the next {@see update()}, {@see create()} or
     * {@see writeDeferred()}, so a before hook sees the new rows on the parent while the
     * database, and each row's original attributes, still hold the old ones. The passes then
     * run in order, each finished before the next, so a unique owner and position index holds
     * throughout: the deletes, each moving row saved at its temporary position, the kept rows,
     * then the new rows. With `$flush` they run now, in their own transaction.
     */
    public function writeLinkRows(string $type, object $parent, MorphToMany $relation, LinkRowWritePlan $plan, bool $flush = true): object
    {
        \assert($parent instanceof Model);
        $fields = $relation->linkRowFields();
        \assert($fields !== null && \is_a($fields->through, Model::class, true));
        if (!$relation->writesLinkRows()) {
            throw new \LogicException(\sprintf('MorphToMany relation "%s" declares fillUsing(), which writes its link rows, so it has no link-row plan to apply.', $relation->name()));
        }

        $name = $relation->column() ?? $relation->name();
        $position = LinkRowWritePlan::positionColumn($relation);

        $deleted = [];
        foreach ($plan->deletes as $member) {
            if ($member->row instanceof Model) {
                $deleted[\spl_object_id($member->row)] = $member->row;
            }
        }

        $temporary = [];
        foreach ($plan->temporary as $write) {
            $at = $position !== null ? ($write->values[$position] ?? null) : null;
            if ($write->member->row instanceof Model && $at !== null) {
                $temporary[] = [$write->member->row, $at];
            }
        }

        $updated = [];
        foreach ($plan->updates as $write) {
            $row = $write->member->row;
            if ($row instanceof Model) {
                $this->fillLinkRow($row, $relation, $write->values);
                $row = $write->fillAdditional($relation, $row);
                \assert($row instanceof Model);
                $updated[] = $row;
            }
        }

        $class = $fields->through;
        $inserted = [];
        foreach ($plan->inserts as $write) {
            $row = new $class();
            $owner = \method_exists($row, $fields->owner) ? $row->{$fields->owner}() : null;
            $values = $write->values;
            unset($values[$fields->owner]);
            if ($owner instanceof BelongsTo) {
                $owner->associate($parent);
            } else {
                $row->setAttribute($fields->owner, StoredKey::keyOf($parent));
            }
            $this->fillLinkRow($row, $relation, $values);
            $row = $write->fillAdditional($relation, $row);
            \assert($row instanceof Model);
            $inserted[] = $row;
        }

        // The parent holds the rows the write leaves, the new ones last, until the passes run.
        $loaded = $parent->relationLoaded($name) ? $parent->getRelation($name) : $parent->getRelationValue($name);
        $kept = [];
        foreach (\is_iterable($loaded) ? $loaded : [] as $row) {
            if ($row instanceof Model && !isset($deleted[\spl_object_id($row)])) {
                $kept[] = $row;
            }
        }
        $parent->setRelation($name, $parent->newCollection([...$kept, ...$inserted]));

        $this->hold($parent, [static function () use ($parent, $name, $deleted, $temporary, $updated, $inserted, $position): void {
            foreach ($deleted as $row) {
                $row->delete();
            }
            foreach ($temporary as [$row, $at]) {
                \assert($position !== null);
                $final = $row->getAttribute($position);
                $row->setAttribute($position, $at);
                $row->save();
                $row->setAttribute($position, $final);
            }
            foreach ($updated as $row) {
                $row->save();
            }
            foreach ($inserted as $row) {
                $row->save();
            }

            $parent->unsetRelation($name);
        }], $flush);

        return $parent;
    }

    /**
     * Sets a link row's fields from a plan's values, a date-time pivot value moved into the
     * storage zone as a join's pivot value is.
     *
     * @param array<string, mixed> $values
     */
    private function fillLinkRow(Model $row, MorphToMany $relation, array $values): void
    {
        $dates = new NaiveDateTimeStorage();
        $fields = [];
        foreach ($relation->pivotFields() as $field) {
            $fields[$field->column() ?? $field->name()] = $field;
        }

        foreach ($values as $column => $value) {
            $field = $fields[$column] ?? null;
            if ($field instanceof Union) {
                $value = $field->toStoredForm($value);
            } elseif ($value instanceof \DateTimeInterface && !$field instanceof Date && !$field instanceof Time
                && ($dates->isNaive($row, $column) || !$row->hasCast($column))) {
                $value = $dates->toStorage($value);
            }
            $row->setAttribute($column, $value);
        }
    }

    /**
     * A replace or add on a `hasMany` positioned with `positionedBy()`, whose positions live on
     * the related rows: a replace orphans the dropped rows and gives each member its linkage
     * index, an add appends the new members after the highest position. Each member takes its
     * final position and foreign key on the model. Core's {@see Positions::plan()} orders the
     * saves returned so a unique owner and position index never sees two rows at one position:
     * the dropped rows are orphaned, every row that moves is parked past the positions in use,
     * then each member is adopted at its final position.
     *
     * @param HasOneOrMany<Model, Model, mixed> $eloquentRelation
     * @param array<string, Model>              $rows             the current members, by key
     * @param list<Model>                       $incoming
     *
     * @return list<\Closure(): void>
     */
    private function mutatePositionedHasMany(Model $parent, string $method, HasOneOrMany $eloquentRelation, RelationInterface $relation, array $rows, array $incoming, Mode $mode, string $position, string $foreignKey, ?string $morphType): array
    {
        $current = [];
        foreach ($rows as $key => $row) {
            $at = $row->getAttribute($position);
            $current[$key] = \is_numeric($at) ? (int) $at : 0;
        }

        $byKey = [];
        foreach ($incoming as $member) {
            $byKey[$this->key($member)] = $member;
        }

        $target = $mode === Mode::Replace
            ? Positions::forReplace(\array_keys($byKey))
            : $current + Positions::forAdd($current, \array_keys($byKey));
        $plan = Positions::plan($current, $target);

        $writes = [];
        foreach ($plan->removed as $key) {
            $writes[] = $this->orphanLater($rows[$key], $foreignKey, $morphType, new FullReplacementProhibited($relation->name()));
        }
        foreach ($plan->temporary as $key => $at) {
            $row = $rows[$key];
            $final = $plan->final[$key];
            $writes[] = static function () use ($row, $position, $at, $final): void {
                $row->setAttribute($position, $at);
                $row->save();
                $row->setAttribute($position, $final);
            };
        }
        foreach ($plan->final as $key => $at) {
            $member = $rows[$key] ?? $byKey[$key];
            $member->setAttribute($position, $at);
            $writes[] = $this->adopt($eloquentRelation, $member);
        }

        $members = [];
        foreach ($target as $key => $at) {
            $members[$at] = $rows[$key] ?? $byKey[$key];
        }
        \ksort($members);
        $parent->setRelation($method, $parent->newCollection(\array_values($members)));

        return $writes;
    }

    public function currentOwners(string $type, object $parent, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage): array
    {
        \assert($parent instanceof Model);

        $method = $relation->column() ?? $relation->name();
        if (!\method_exists($parent, $method)) {
            return [];
        }
        $eloquentRelation = $parent->{$method}();
        if (!$eloquentRelation instanceof HasOneOrMany) {
            return [];
        }

        $identifiers = $linkage instanceof ToOneRelationship
            ? ($linkage->resourceIdentifier !== null ? [$linkage->resourceIdentifier] : [])
            : $linkage->resourceIdentifiers;

        // Every member, then every owner class's owners, in one query each, so the check costs
        // the same however many members the write names.
        $members = $this->findAllRelated($relation, \array_values($identifiers));
        $moving = [];
        $ownerKeys = [];
        foreach (\array_values($identifiers) as $index => $identifier) {
            $member = $members[$index] ?? null;
            if (!$member instanceof Model || $this->isMemberOf($eloquentRelation, $member)) {
                continue;
            }

            $ownerKey = StoredKey::on($member, $eloquentRelation->getForeignKeyName());

            $ownerClass = $parent::class;
            if ($eloquentRelation instanceof MorphOneOrMany) {
                $alias = $member->getAttribute($eloquentRelation->getMorphType());
                $ownerClass = \is_string($alias) ? (Relation::getMorphedModel($alias) ?? $alias) : null;
            }

            // A row with no key, or a key no row answers to, has no parent: it is reported
            // with a null owner, so the handler checks the row alone.
            $ownerKey = \is_string($ownerClass) && \is_a($ownerClass, Model::class, true) ? StoredKey::comparable($ownerKey) : null;
            if ($ownerKey !== null) {
                \assert(\is_string($ownerClass));
                $ownerKeys[$ownerClass][$ownerKey] = $ownerKey;
            }
            $moving[] = [$identifier, $member, $ownerClass, $ownerKey];
        }

        $ownersByClass = [];
        foreach ($ownerKeys as $ownerClass => $keys) {
            \assert(\is_a($ownerClass, Model::class, true));
            $localKey = $eloquentRelation->getLocalKeyName();
            // Unscoped, so an owner hidden by a global scope is still found and checked.
            foreach ($ownerClass::query()->withoutGlobalScopes()->whereIn($localKey, \array_values($keys))->get() as $owner) {
                $value = StoredKey::comparable(StoredKey::on($owner, $localKey));
                if ($value !== null) {
                    $ownersByClass[$ownerClass][$value] = $owner;
                }
            }
        }

        $owners = [];
        foreach ($moving as [$identifier, $member, $ownerClass, $ownerKey]) {
            $owner = $ownerKey !== null && \is_string($ownerClass) ? ($ownersByClass[$ownerClass][$ownerKey] ?? null) : null;
            $ownerType = null;
            if ($owner instanceof Model && \is_string($ownerClass)) {
                $mapped = $ownerClass === $parent::class ? $type : \array_search($ownerClass, $this->modelByType, true);
                $ownerType = \is_string($mapped) ? $mapped : null;
            }

            $owners[] = [
                'memberType' => $this->relatedType($relation, $identifier),
                'member' => $member,
                'ownerType' => $ownerType,
                'owner' => $ownerType !== null ? $owner : null,
            ];
        }

        return $owners;
    }

    /**
     * Whether the related row currently belongs to the relation's parent: its FK holds the
     * parent's key and, for a morph relation, its `*_type` names the parent's class.
     *
     * @param HasOneOrMany<Model, Model, mixed> $eloquentRelation
     */
    private function isMemberOf(HasOneOrMany $eloquentRelation, Model $member): bool
    {
        // Both keys as stored, read past any cast.
        $parentKey = StoredKey::comparable(StoredKey::on($eloquentRelation->getParent(), $eloquentRelation->getLocalKeyName()));
        $foreignKey = StoredKey::comparable(StoredKey::on($member, $eloquentRelation->getForeignKeyName()));
        if ($parentKey === null || $parentKey !== $foreignKey) {
            return false;
        }

        return !$eloquentRelation instanceof MorphOneOrMany
            || $member->getAttribute($eloquentRelation->getMorphType()) === $eloquentRelation->getMorphClass();
    }

    /**
     * Join-table to-many (a {@see BelongsToMany} or its polymorphic {@see \Illuminate\Database\Eloquent\Relations\MorphToMany}):
     * Replace `sync()`s the incoming members (inserting new join rows, dropping absent ones),
     * Add `syncWithoutDetaching()`s (idempotent), Remove `detach()`es.
     *
     * For a relation with **declared writable pivot fields** each member carries its pivot
     * `meta.pivot`, so the payload is a `relatedId => [pivotColumn => value]` map: `sync()`/
     * `syncWithoutDetaching()` insert a new join row with those columns or update an existing
     * row's columns in place (Eloquent's `updateExistingPivot` writes only the supplied
     * columns, so a partial reorder preserves the rest). A member's writable set is resolved
     * per its context — an already-attached member is an update, a genuinely-new one a create —
     * matching the merge-before-validate pass; a readOnly pivot field is never written from
     * meta (it takes its server-owned default on insert). A bare join (no pivot fields) or a
     * Remove uses the id-only form.
     *
     * The parent holds the members as the loaded relation, and the join statements are returned
     * to run later.
     *
     * @param BelongsToMany<Model, Model> $eloquentRelation
     *
     * @return list<\Closure(): void>
     */
    private function mutateBelongsToMany(Model $parent, string $method, BelongsToMany $eloquentRelation, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage, Mode $mode): array
    {
        if (!$linkage instanceof ToManyRelationship) {
            return []; // a to-one linkage to a to-many relation is a cardinality error, caught upstream
        }

        // Linkage ids arrive as WIRE ids; decode each to its storage key (by the member's
        // own related type) before it becomes a join-row key — an undecodable
        // token raises the same 404 a missing target would. A type with no encoder decodes
        // to itself, so the path is byte-identical to today for the common case.
        $keys = $this->joinKeys($eloquentRelation, $relation, $linkage->resourceIdentifiers, $mode);
        $ids = \array_values($keys);

        // The join is written by raw id, past any global scope on the related model, so the ids
        // are checked against the scoped read first, and a replace keeps the hidden members.
        $hidden = $this->hiddenJoinedIds($eloquentRelation, $ids, $mode);
        $this->holdJoinedMembers($parent, $method, $eloquentRelation, $relation, $linkage, $mode);

        $position = $mode !== Mode::Remove ? PositionColumn::of($relation) : null;
        if ($position !== null) {
            return $this->mutatePositionedJoin($eloquentRelation, $relation, $linkage, $mode, $keys, $hidden, $position);
        }

        // A Remove carries no pivot meta, and a bare join, or one whose pivot fields are all
        // computed, has no pivot columns — the id-only sync/attach/detach form covers both.
        if ($mode === Mode::Remove || !$relation instanceof PivotRelation || !self::writesPivotColumns($relation)) {
            return [match ($mode) {
                Mode::Replace => static function () use ($eloquentRelation, $ids, $hidden): void {
                    $eloquentRelation->sync([...$ids, ...$hidden]);
                },
                Mode::Add => static function () use ($eloquentRelation, $ids): void {
                    $eloquentRelation->syncWithoutDetaching($ids);
                },
                // A join row may keep a uuid-like key in either case.
                Mode::Remove => static function () use ($eloquentRelation, $ids): void {
                    $eloquentRelation->detach(StoredIdForms::forms(null, $ids));
                },
            }];
        }

        // Which members are already attached — so each resolves its writable pivot set in the
        // right (create vs update) context, exactly as the validator's merge-before-validate
        // pass determined it. `allRelatedIds()` reads the join rows, so the set holds STORAGE
        // keys — the decoded linkage ids compare against it directly.
        $attached = [];
        foreach ($eloquentRelation->allRelatedIds() as $existing) {
            $attached[StoredKey::comparable($existing) ?? ''] = true;
        }

        $payload = [];
        foreach ($linkage->resourceIdentifiers as $index => $identifier) {
            $storageId = $keys[$index] ?? null;
            if (!\is_scalar($storageId)) {
                continue;
            }
            $creating = !isset($attached[(string) $storageId]);
            $payload[(string) $storageId] = $this->pivotAttributes($eloquentRelation, $relation, $identifier->meta, $creating);
        }

        if ($mode === Mode::Add) {
            return [static function () use ($eloquentRelation, $payload): void {
                $eloquentRelation->syncWithoutDetaching($payload);
            }];
        }

        // A hidden member's pivot row is left as it is: sync() updates an attached row only
        // when given attributes.
        foreach ($hidden as $id) {
            $payload[$id] ??= [];
        }

        return [static function () use ($eloquentRelation, $payload): void {
            $eloquentRelation->sync($payload);
        }];
    }

    /**
     * Sets the parent's loaded relation to the members a join write leaves visible: a replace's
     * linkage, an add's current members and new ones, a remove's current members less the ones
     * it removes. The members' pivot attributes are the ones stored until the write runs.
     *
     * @param BelongsToMany<Model, Model> $eloquentRelation
     */
    private function holdJoinedMembers(Model $parent, string $method, BelongsToMany $eloquentRelation, RelationInterface $relation, ToManyRelationship $linkage, Mode $mode): void
    {
        $members = [];
        if ($mode !== Mode::Replace) {
            foreach ($eloquentRelation->get() as $row) {
                \assert($row instanceof Model);
                $members[$this->key($row)] = $row;
            }
        }
        foreach ($this->incomingModels($relation, $linkage) as $member) {
            if ($mode === Mode::Remove) {
                unset($members[$this->key($member)]);
            } else {
                $members[$this->key($member)] ??= $member;
            }
        }

        $parent->setRelation($method, $parent->newCollection(\array_values($members)));
    }

    /**
     * A replace or add on a join positioned with `positionedBy()`: a replace gives each member
     * its linkage index, any member a scope hides following them, and an add appends the new
     * members after the highest position. Core's {@see Positions::plan()} orders the writes so a
     * unique owner and position index never sees two rows at one position: the dropped rows are
     * detached, every row that moves is parked past the positions in use, and then each member
     * takes its final position and its `meta.pivot` values, new members attaching there.
     *
     * @param BelongsToMany<Model, Model> $eloquentRelation
     * @param array<int, mixed>           $keys             the incoming storage ids, by linkage index
     * @param list<string>                $hidden           the attached ids a scope hides
     *
     * @return list<\Closure(): void>
     */
    private function mutatePositionedJoin(BelongsToMany $eloquentRelation, RelationInterface $relation, ToManyRelationship $linkage, Mode $mode, array $keys, array $hidden, string $position): array
    {
        $ids = \array_values($keys);
        $relatedKey = $eloquentRelation->getRelatedPivotKeyName();
        $current = [];
        foreach ($eloquentRelation->newPivotQuery()->get([$relatedKey, $position]) as $row) {
            $key = StoredKey::comparable($row->{$relatedKey} ?? null);
            $at = $row->{$position} ?? null;
            if ($key !== null) {
                $current[$key] = \is_numeric($at) ? (int) $at : 0;
            }
        }

        $incoming = $this->stringKeys($ids);
        $target = $mode === Mode::Replace
            ? Positions::forReplace([...$incoming, ...$hidden])
            : $current + Positions::forAdd($current, $incoming);
        $plan = Positions::plan($current, $target);

        $stored = $relation instanceof PivotRelation && self::writesPivotColumns($relation);
        $payload = [];
        foreach ($linkage->resourceIdentifiers as $index => $identifier) {
            $storageId = $keys[$index] ?? null;
            if (!\is_scalar($storageId)) {
                continue;
            }
            $key = (string) $storageId;
            $payload[$key] = $stored ? $this->pivotAttributes($eloquentRelation, $relation, $identifier->meta, !isset($current[$key])) : [];
        }
        foreach ($plan->final as $key => $at) {
            $payload[$key] = [...($payload[$key] ?? []), $position => $at];
        }

        return [static function () use ($eloquentRelation, $plan, $position, $payload): void {
            if ($plan->removed !== []) {
                $eloquentRelation->detach($plan->removed);
            }
            foreach ($plan->temporary as $key => $at) {
                $eloquentRelation->updateExistingPivot($key, [$position => $at]);
            }
            $eloquentRelation->syncWithoutDetaching($payload);
        }];
    }

    /**
     * For a join whose related model has global scopes: throws {@see ResourceNotFound} when an
     * incoming id is not served by the scoped read (hidden or absent alike), and, for a replace,
     * returns the attached ids the scopes hide so the sync keeps them. Without global scopes it
     * returns none and checks nothing.
     *
     * @param BelongsToMany<Model, Model> $eloquentRelation
     * @param list<mixed>                 $ids              the incoming storage ids
     *
     * @return list<string>
     */
    private function hiddenJoinedIds(BelongsToMany $eloquentRelation, array $ids, Mode $mode): array
    {
        $related = $eloquentRelation->getRelated();
        if ($related->getGlobalScopes() === []) {
            return [];
        }

        $keyColumn = $related->qualifyColumn($eloquentRelation->getRelatedKeyName());
        // Read past the key's cast, so the stored keys compare with the incoming ones, a
        // uuid-like key in either case.
        $visible = \array_map(StoredIdForms::comparable(...), $this->stringKeys($related->newQuery()->whereIn($keyColumn, StoredIdForms::forms(null, $ids))->toBase()->pluck($keyColumn)->all()));
        foreach ($ids as $id) {
            $id = StoredKey::comparable($id);
            if ($id === null || !\in_array(StoredIdForms::comparable($id), $visible, true)) {
                throw new ResourceNotFound();
            }
        }

        if ($mode !== Mode::Replace) {
            return [];
        }

        $attachedVisible = $this->stringKeys($eloquentRelation->toBase()->pluck($keyColumn)->all());

        return \array_values(\array_diff($this->stringKeys($eloquentRelation->allRelatedIds()->all()), $attachedVisible));
    }

    /**
     * @param array<mixed> $keys
     *
     * @return list<string>
     */
    private function stringKeys(array $keys): array
    {
        $strings = [];
        foreach ($keys as $key) {
            $key = StoredKey::comparable($key);
            if ($key !== null) {
                $strings[] = $key;
            }
        }

        return $strings;
    }

    /**
     * Whether a pivot relation writes columns of its join row: it stores a pivot field, or
     * its additionalProperties entry takes the undeclared members through a fill hook.
     */
    private static function writesPivotColumns(PivotRelation $relation): bool
    {
        return $relation->storedPivotFields() !== [] || ($relation->pivotAdditionalProperties()?->fills() ?? false);
    }

    /**
     * The pivot-column payload for one linkage member: each writable pivot field present in
     * the member's `meta.pivot` mapped to its `column ?? name`, its wire value coerced through
     * the field's own {@see FieldInterface::castWireValue()} (an `Integer` → int, a `DateTime`
     * → `\DateTimeImmutable`) — the type's value cast alone, request-independent. A field
     * absent from meta is left out (its stored value is preserved on update, its server default
     * taken on insert); a readOnly field is never in the writable set, so never written.
     *
     * @param BelongsToMany<Model, Model> $eloquentRelation
     * @param array<string, mixed>        $meta             the linkage member's full meta (pivot values nest under `pivot`)
     *
     * @return array<string, mixed> a `pivotColumn => value` map (possibly empty)
     */
    private function pivotAttributes(BelongsToMany $eloquentRelation, PivotRelation $relation, array $meta, bool $creating): array
    {
        $pivotClass = $eloquentRelation->getPivotClass();
        $pivotModel = new $pivotClass();
        $dates = new NaiveDateTimeStorage();

        $pivot = $meta['pivot'] ?? [];
        if (!\is_array($pivot)) {
            return [];
        }

        $attributes = [];
        foreach ($relation->writablePivotFields($creating) as $field) {
            if (!\array_key_exists($field->name(), $pivot)) {
                continue;
            }
            $column = $field->column() ?? $field->name();
            /** @var mixed $raw */
            $raw = $pivot[$field->name()];
            /** @var mixed $value */
            $value = $field instanceof AbstractFieldValue ? $field->castWireValueFor($raw, $creating) : $field->castWireValue($raw);

            // A union is stored in its stored form, so a date member writes its string. A
            // pivot column is otherwise written as Y-m-d H:i:s whatever offset the value
            // carries, so a date-time moves into the storage zone unless the pivot model
            // gives the column a cast of its own.
            if ($field instanceof Union) {
                $value = $field->toStoredForm($value);
            } elseif ($value instanceof \DateTimeInterface && !$field instanceof Date && !$field instanceof Time
                && ($dates->isNaive($pivotModel, $column) || !$pivotModel->hasCast($column))) {
                $value = $dates->toStorage($value);
            }

            $attributes[$column] = $value;
        }

        // The members the pivot's additionalProperties entry takes go to its fillUsing() hook,
        // which sets them on a pivot model; what it set joins the row's columns.
        $entry = $relation->pivotAdditionalProperties();
        if ($entry !== null && $entry->fills()) {
            $shape = $relation->pivotMetaShape();
            $members = $shape->additionalMembers($pivot);
            if ($members !== []) {
                $before = $pivotModel->getAttributes();
                $data = [];
                foreach ($pivot as $key => $value) {
                    $data[(string) $key] = $value;
                }
                $normalized = [];
                foreach ($shape->normalize($members) as $key => $value) {
                    $normalized[(string) $key] = $value;
                }
                $filled = $entry->fill($pivotModel, $normalized, $data);
                $row = $filled instanceof Model ? $filled : $pivotModel;
                // A custom pivot class casts what it is handed as it saves; the plain one
                // inserts the stored form.
                $casts = $pivotClass !== Pivot::class;
                foreach ($row->getAttributes() as $column => $value) {
                    if (!\array_key_exists($column, $before) || $before[$column] !== $value) {
                        $attributes[$column] = $casts ? $row->getAttribute($column) : $value;
                    }
                }
            }
        }

        return $attributes;
    }

    /**
     * The loaded related models for a linkage, resolved through the `type → model` map by
     * each identifier's OWN type (so a polymorphic member resolves to the right class),
     * skipping an id that resolves to no persisted row. Used by the inverse-FK arms, which
     * re-parent existing related rows.
     *
     * @return list<Model>
     */
    private function incomingModels(RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage): array
    {
        $identifiers = $linkage instanceof ToOneRelationship
            ? ($linkage->resourceIdentifier !== null ? [$linkage->resourceIdentifier] : [])
            : $linkage->resourceIdentifiers;

        $found = $this->findAllRelated($relation, $identifiers);
        $models = [];
        foreach ($identifiers as $index => $identifier) {
            $model = $found[$index] ?? null;
            if ($model instanceof Model) {
                $models[] = $model;
            } else {
                $this->assertUnscoped($relation, $identifier);
            }
        }

        return $models;
    }

    /**
     * The persisted related model for an identifier, or `null` when the type is unmapped or
     * no row matches the id. The related type is the identifier's own `type` (polymorphic
     * safe), falling back to the relation's single declared related type. The identifier's
     * `id` is a WIRE id, decoded to its storage key before the find when the related type
     * declares an id encoder.
     */
    private function findRelated(RelationInterface $relation, ResourceIdentifier $identifier): ?Model
    {
        $relatedType = $this->relatedType($relation, $identifier);
        $class = $this->modelByType[$relatedType] ?? null;
        if ($class === null || $identifier->id === null) {
            return null;
        }

        $alternate = $this->keys->column($relatedType);
        if ($alternate !== null) {
            $query = $class::query();
            $forms = $this->keys->storedForms($relatedType, $query->getModel(), $alternate, [$identifier->id]);
            $found = $forms === [] ? null : $query->whereIn($query->getModel()->qualifyColumn($alternate), $forms)->first();

            return $found instanceof Model ? $found : null;
        }

        $key = $this->storedLinkageKey($relatedType, $identifier->id);
        $forms = StoredIdForms::forms(null, [$key]);
        $found = \count($forms) > 1 ? $class::query()->whereKey($forms)->first() : $class::query()->find($key);

        return $found instanceof Model ? $found : null;
    }

    /**
     * The persisted related models for `$identifiers`, keyed by each identifier's index, read
     * with one query per related type, so resolving a to-many costs the same for 2 ids as for
     * 200. An identifier whose type is unmapped or whose id no row holds is left out.
     *
     * @param array<int, ResourceIdentifier> $identifiers
     *
     * @return array<int, Model>
     */
    private function findAllRelated(RelationInterface $relation, array $identifiers): array
    {
        $keysByType = [];
        $alternateIds = [];
        foreach ($identifiers as $identifier) {
            $relatedType = $this->relatedType($relation, $identifier);
            if ($identifier->id === null || !isset($this->modelByType[$relatedType])) {
                continue;
            }
            // An alternate key is read by its own column, in one query per type below.
            if ($this->keys->column($relatedType) !== null) {
                $alternateIds[$relatedType][] = $identifier->id;

                continue;
            }

            $key = $this->storedLinkageKey($relatedType, $identifier->id);
            if (\is_int($key) || \is_string($key)) {
                // A uuid-like key may be stored in either case.
                foreach (StoredIdForms::forms(null, [$key]) as $form) {
                    if (\is_int($form) || \is_string($form)) {
                        $keysByType[$relatedType][(string) $form] = $form;
                    }
                }
            }
        }

        $byKey = [];
        foreach ($keysByType as $relatedType => $keys) {
            $class = $this->modelByType[$relatedType];
            foreach ($class::query()->findMany(\array_values($keys)) as $model) {
                if ($model instanceof Model) {
                    $byKey[$relatedType][StoredIdForms::comparable($this->key($model))] = $model;
                }
            }
        }

        $byAlternate = [];
        foreach ($alternateIds as $relatedType => $ids) {
            $alternate = $this->keys->column($relatedType);
            \assert($alternate !== null);
            $query = $this->modelByType[$relatedType]::query();
            $forms = $this->keys->storedForms($relatedType, $query->getModel(), $alternate, $ids);
            foreach ($forms === [] ? [] : $query->whereIn($query->getModel()->qualifyColumn($alternate), $forms)->get() as $model) {
                $valueKey = AlternateKeys::matchKey(StoredKey::on($model, $alternate));
                if ($valueKey !== null) {
                    $byAlternate[$relatedType][$valueKey] = $model;
                }
            }
        }

        $found = [];
        foreach ($identifiers as $index => $identifier) {
            $relatedType = $this->relatedType($relation, $identifier);
            if ($identifier->id === null || !isset($this->modelByType[$relatedType])) {
                continue;
            }

            if (isset($alternateIds[$relatedType])) {
                $model = null;
                foreach ($this->keys->storedForms($relatedType, new ($this->modelByType[$relatedType])(), (string) $this->keys->column($relatedType), [$identifier->id]) as $form) {
                    $model ??= $byAlternate[$relatedType][AlternateKeys::matchKey($form) ?? ''] ?? null;
                }
                if ($model !== null) {
                    $found[$index] = $model;
                }

                continue;
            }

            $key = $this->storedLinkageKey($relatedType, $identifier->id);
            $model = \is_int($key) || \is_string($key) ? ($byKey[$relatedType][StoredIdForms::comparable($key)] ?? null) : null;
            if ($model !== null) {
                $found[$index] = $model;
            }
        }

        return $found;
    }

    /**
     * A model instance for a to-one {@see BelongsTo}/{@see MorphTo} target to associate:
     * the persisted row when it exists, else a keyed blank of the mapped class so
     * {@see BelongsTo::associate()} can still set the FK (and the morph `*_type`). The handler
     * has already refused an id no row holds with a `404`, so a blank only stands in for a row
     * the find could not see.
     */
    private function referenceFor(RelationInterface $relation, ResourceIdentifier $identifier): Model
    {
        $found = $this->findRelated($relation, $identifier);
        if ($found instanceof Model) {
            return $found;
        }

        $this->assertUnscoped($relation, $identifier);

        $class = $this->modelByType[$this->relatedType($relation, $identifier)] ?? throw new \LogicException(\sprintf(
            'The %s cannot resolve the related model for the unmapped type "%s".',
            self::class,
            $this->relatedType($relation, $identifier),
        ));

        $blank = new $class();
        if ($identifier->id !== null) {
            // The FK holds the STORAGE key, so the wire id decodes first —
            // never a raw wire token keyed into an integer column.
            $blank->setAttribute(
                $blank->getKeyName(),
                $this->decodeLinkageId($this->relatedType($relation, $identifier), $identifier->id),
            );
        }

        return $blank;
    }

    /**
     * Throws {@see ResourceNotFound} for an id {@see findRelated()} missed when the related model
     * has global scopes: the row may exist but be hidden by them, so it is treated as absent
     * rather than attached by key. A model without global scopes keeps the unscoped behaviour.
     */
    private function assertUnscoped(RelationInterface $relation, ResourceIdentifier $identifier): void
    {
        $class = $this->modelByType[$this->relatedType($relation, $identifier)] ?? null;
        if ($class !== null && $identifier->id !== null && (new $class())->getGlobalScopes() !== []) {
            throw new ResourceNotFound();
        }
    }

    /**
     * The related JSON:API type for a linkage member: its own `type` when present
     * (polymorphic safe), else the relation's single declared related type.
     */
    private function relatedType(RelationInterface $relation, ResourceIdentifier $identifier): string
    {
        return $identifier->type !== '' ? $identifier->type : ($relation->relatedTypes()[0] ?? '');
    }

    /**
     * Orphans an inverse-FK related model by nulling its foreign key — and, for a polymorphic
     * inverse FK ({@see MorphOneOrMany}), its `*_type` morph discriminator too — then persisting
     * it. Nulling only the FK on a morph relation would leave a dangling `*_type`. A row whose
     * FK can't be nulled (a NOT NULL column) can't leave the relationship, so the write is
     * refused with `$refusal` (a `403`) rather than surfacing the constraint error.
     */
    private function orphan(Model $member, string $foreignKey, ?string $morphType, RemovalProhibited|FullReplacementProhibited $refusal): void
    {
        $member->setAttribute($foreignKey, null);
        if ($morphType !== null) {
            $member->setAttribute($morphType, null);
        }

        try {
            $member->save();
        } catch (QueryException $exception) {
            // SQLSTATE class 23 is an integrity constraint violation.
            if (\str_starts_with((string) $exception->getCode(), '23')) {
                throw $refusal;
            }

            throw $exception;
        }
    }

    /**
     * Decodes a linkage member's wire id to its storage key when the RELATED type declares
     * an id encoder; otherwise (no encoder, wire == storage) returns it unchanged — the
     * write twin of the provider's route-`{id}` decode (mirroring the bundle's
     * `DoctrineDataPersister::decodeLinkageId()`). An undecodable id can key no row, so it
     * surfaces as the same `404` a missing target raises — never a raw wire token written
     * into an integer FK/join column.
     */
    private function decodeLinkageId(string $relatedType, string $id): mixed
    {
        // An alternate key resolves to the primary key of the row holding it.
        $alternate = $this->keys->column($relatedType);
        $class = $this->modelByType[$relatedType] ?? null;
        if ($alternate !== null && $class !== null) {
            return $this->keys->keysOfWireIds($relatedType, $class::query(), $alternate, [$id])[$id] ?? throw new ResourceNotFound();
        }

        $encoder = $this->encoderFor($relatedType);
        if ($encoder !== null) {
            return $encoder->decode($id) ?? throw new ResourceNotFound();
        }

        // An integer key is keyed by its canonical form only, as the bundle's Doctrine
        // persister converts it, so `abc` or `01` names no row.
        if ($this->hasIntegerKey($relatedType) && (string) (int) $id !== $id) {
            throw new ResourceNotFound();
        }

        return $id;
    }

    /**
     * A linkage member's wire id as the related model stores its key: decoded, then set through
     * the key's value-object cast when it declares one. A type whose `Id` reads an alternate
     * key resolves it to the primary key of the row holding it, from `$resolved` when given.
     *
     * @param array<string, array<string, mixed>>|null $resolved primary keys by type and wire id
     *
     * @throws ResourceNotFound when no row holds an alternate key
     */
    private function storedLinkageKey(string $relatedType, string $id, ?array $resolved = null): mixed
    {
        // An alternate key resolves to the primary key as its row stores it.
        if ($this->keys->column($relatedType) !== null) {
            return $resolved !== null ? ($resolved[$relatedType][$id] ?? throw new ResourceNotFound()) : $this->decodeLinkageId($relatedType, $id);
        }

        $decoded = $this->decodeLinkageId($relatedType, $id);
        $class = $this->modelByType[$relatedType] ?? null;
        if ($class === null) {
            return $decoded;
        }
        $model = new $class();

        return StoredKey::of($model, $model->getKeyName(), $decoded);
    }

    /**
     * Each linkage member's key as a join row should hold it, by linkage index. A uuid-like
     * key, which a text column may keep in either case, is the one a join row already holds
     * for it, or else the related row's own key, so a write neither stores the case the
     * linkage spelled nor attaches a member twice. Any other key is its stored form.
     *
     * @param BelongsToMany<Model, Model> $eloquentRelation
     * @param list<ResourceIdentifier>    $identifiers
     *
     * @return array<int, mixed>
     */
    private function joinKeys(BelongsToMany $eloquentRelation, RelationInterface $relation, array $identifiers, Mode $mode): array
    {
        // The alternate keys of each type resolve to primary keys in one query.
        $alternateIds = [];
        foreach ($identifiers as $identifier) {
            $relatedType = $this->relatedType($relation, $identifier);
            if ($identifier->id !== null && $this->keys->column($relatedType) !== null) {
                $alternateIds[$relatedType][] = $identifier->id;
            }
        }
        // A join row holds the related key the relation names, which may be the alternate key.
        $resolved = [];
        foreach ($alternateIds as $relatedType => $ids) {
            $resolved[$relatedType] = $this->keys->keysOfWireIds($relatedType, $this->modelByType[$relatedType]::query(), (string) $this->keys->column($relatedType), $ids, $eloquentRelation->getRelatedKeyName());
        }

        $keys = [];
        $caseless = [];
        foreach ($identifiers as $index => $identifier) {
            if ($identifier->id === null) {
                continue;
            }
            $keys[$index] = $this->storedLinkageKey($this->relatedType($relation, $identifier), $identifier->id, $resolved);
            if (\is_string($keys[$index]) && StoredIdForms::isUuidLike($keys[$index])) {
                $caseless[] = $keys[$index];
            }
        }
        if ($caseless === [] || $mode === Mode::Remove) {
            return $keys;
        }

        $held = [];
        $related = $eloquentRelation->getRelated();
        $relatedKey = $related->qualifyColumn($eloquentRelation->getRelatedKeyName());
        foreach ($related->newQueryWithoutScopes()->whereIn($relatedKey, StoredIdForms::forms(null, $caseless))->toBase()->pluck($relatedKey) as $key) {
            $compared = StoredKey::comparable($key);
            if ($compared !== null) {
                $held[StoredIdForms::comparable($compared)] = $key;
            }
        }
        foreach ($eloquentRelation->allRelatedIds() as $key) {
            $compared = StoredKey::comparable($key);
            if ($compared !== null) {
                $held[StoredIdForms::comparable($compared)] = $key;
            }
        }
        foreach ($keys as $index => $key) {
            if (\is_string($key)) {
                $keys[$index] = $held[StoredIdForms::comparable($key)] ?? $key;
            }
        }

        return $keys;
    }

    private function hasIntegerKey(string $type): bool
    {
        $class = $this->modelByType[$type] ?? null;

        return $class !== null && \in_array((new $class())->getKeyType(), ['int', 'integer'], true);
    }

    /**
     * The id encoder declared by `$type`'s resource, or `null` when wire == storage (no
     * resource / no Id field / no encoder — today's behaviour). The resolver is
     * injected, or resolved lazily from the container once so the hand-constructed
     * reference wiring keeps working; outside a container (a bare unit test) every type
     * resolves encoder-less.
     */
    private function encoderFor(string $type): ?IdEncoderInterface
    {
        return $this->idEncoders()?->encoderFor($type);
    }

    private function idEncoders(): ?IdEncoderResolver
    {
        if (!$this->idEncodersResolved) {
            $container = Container::getInstance();
            $this->idEncoders = $container->bound(IdEncoderResolver::class)
                ? $container->make(IdEncoderResolver::class)
                : null;
            $this->idEncodersResolved = true;
        }

        return $this->idEncoders;
    }

    /**
     * A model's primary key as stored, as a string, for set membership on the incoming and
     * current members.
     */
    private function key(Model $model): string
    {
        return StoredKey::comparable(StoredKey::keyOf($model)) ?? '';
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    /**
     * Fails loud (once) when a mapped model resolves to a different connection than the one
     * the batch transaction controls run on. The batch controls
     * ({@see beginTransaction()}/{@see commit()}/{@see rollback()}) open one transaction on
     * `$this->connection`, but each per-op write runs `$model->save()` on the MODEL's own
     * connection: if they differ, the write commits durably outside the batch and
     * {@see rollback()} could not undo it, silently breaking the transactional contract.
     * Enforcing equality up front turns that latent atomic-operations hazard into a
     * clear wiring error.
     */
    private function assertModelsShareTheBatchConnection(): void
    {
        if ($this->connectionsVerified) {
            return;
        }

        /** @var string $default */
        $default = config('database.default', 'default');
        $batch = $this->connection ?? $default;

        foreach ($this->modelByType as $type => $class) {
            $model = new $class();
            \assert($model instanceof Model);
            $modelConnection = $model->getConnectionName() ?? $default;
            if ($modelConnection !== $batch) {
                throw new \LogicException(\sprintf(
                    'The %s batch transaction runs on connection "%s" but the "%s" model (%s) resolves to '
                    . '"%s"; a per-op write would then commit outside the batch transaction and rollback() '
                    . 'could not undo it. Configure the persister with the models\' connection, or align the '
                    . 'models\' $connection.',
                    self::class,
                    $batch,
                    $type,
                    $class,
                    $modelConnection,
                ));
            }
        }

        $this->connectionsVerified = true;
    }
}
