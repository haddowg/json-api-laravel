<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataPersister;

use haddowg\JsonApi\Collection\LinkRows\InMemoryLinkRows;
use haddowg\JsonApi\Collection\LinkRows\LinkRowWritePlan;
use haddowg\JsonApi\Exception\ClientGeneratedIdAlreadyExists;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\AbstractFieldValue;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\Positions;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApiLaravel\DataProvider\InMemoryStore;
use haddowg\JsonApiLaravel\Server\IdEncoderResolver;
use Illuminate\Container\Container;

/**
 * The in-memory write witness: it persists through the same {@see InMemoryStore} an
 * {@see \haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider} reads from, so a created,
 * updated, or deleted resource is immediately visible to reads — the write twin of that
 * provider, mirroring how the Eloquent pair shares one connection.
 *
 * One instance answers for a single `$type`. A `$factory` produces the blank instance the
 * handler hydrates on create (the store holds no class metadata of its own).
 *
 * For relationship mutations the store holds the related **objects** (not raw ids): so
 * {@see mutateRelationship()} resolves a linkage id back to the stored object through the
 * optional `$relatedResolver` — a `(type, id) → ?object` lookup wired across the related
 * types' stores — and sets the parent's association property to that object (or list of
 * objects). A persister with no resolver supports only whole-resource writes. `TModel` is
 * the class of the store's rows, so the factory returns one.
 *
 * @template-covariant TModel of object = object
 */
final class InMemoryDataPersister implements WritesLinkRowsInterface, DefersRelationshipWritesInterface, DataPersisterInterface, DeclaresWriteRefusalsInterface, TransactionalDataPersisterInterface, ReportsCurrentOwners, WritesForeignKeysInterface
{
    /**
     * The parents a link-row write changed with `$flush = false`, saved by
     * {@see writeDeferred()}, keyed by object id.
     *
     * @var array<int, object>
     */
    private array $held = [];

    /**
     * How many parents were held when each transaction began, innermost last.
     *
     * @var list<int>
     */
    private array $heldAt = [];

    /**
     * @param InMemoryStore<TModel>                    $store           the store shared with the read provider
     * @param \Closure(): TModel                       $factory         builds a fresh, unpopulated instance for create
     * @param (\Closure(string, string): ?object)|null $relatedResolver resolves a related (type, id) to the stored object,
     *                                                                  for relationship mutation; null disables it
     */
    public function __construct(
        private readonly string $type,
        private readonly InMemoryStore $store,
        private readonly \Closure $factory,
        private readonly ?\Closure $relatedResolver = null,
    ) {}

    public function supports(string $type): bool
    {
        return $type === $this->type;
    }

    /**
     * The store never refuses to detach a member.
     */
    public function canRefuseDetachment(string $type, RelationInterface $relation): bool
    {
        return false;
    }

    /**
     * The persister itself never answers `404` for linkage.
     */
    public function canMissLinkage(string $type, RelationInterface $relation): bool
    {
        return false;
    }

    /**
     * Snapshots the shared store, so the subsequent in-memory writes can be discarded by
     * {@see rollback()} or kept by {@see commit()} — the in-memory analogue of opening a
     * database transaction.
     */
    public function beginTransaction(): void
    {
        $this->heldAt[] = \count($this->held);
        $this->store->snapshot();
    }

    /**
     * Keeps every write made since {@see beginTransaction()} (discarding the snapshot), the
     * in-memory analogue of committing.
     */
    public function commit(): void
    {
        if (\count($this->held) > (\array_pop($this->heldAt) ?? 0)) {
            throw new \LogicException('Relationship writes held during the write were never saved: call writeDeferred() before the transaction commits.');
        }
        $this->store->discardSnapshot();
    }

    /**
     * Restores the store to its snapshot, discarding every write made since
     * {@see beginTransaction()} — the in-memory analogue of a rollback.
     */
    public function rollback(): void
    {
        \array_pop($this->heldAt);
        $this->held = [];
        $this->store->restore();
    }

    /**
     * The store keeps nothing apart from the models, so a write the handler hands over is
     * made at once, where a hook sees it.
     */
    public function defer(\Closure $write): void
    {
        $write();
    }

    /**
     * Saves the parents the link-row writes since the last write changed. The store keeps no
     * unique position key, so the rows already hold their final positions.
     */
    public function writeDeferred(): void
    {
        $held = $this->held;
        $this->held = [];
        foreach ($held as $parent) {
            $this->store->save($parent);
        }
    }

    public function instantiate(string $type): object
    {
        return ($this->factory)();
    }

    public function create(string $type, object $entity): object
    {
        // A client-supplied id already present on the entity that collides with a stored
        // resource is a `409` CLIENT_GENERATED_ID_ALREADY_EXISTS (core defines the
        // exception; the write layer enforces it) rather than a silent overwrite. A
        // server-generated create carries no id yet (idOf() is null — the store mints one
        // in save()), so it never trips this.
        $id = $this->store->idOf($entity);
        $stored = $id !== null ? $this->store->find($id) : null;
        // A before hook that saved the entity already holds its own id.
        if ($id !== null && $stored !== null && $stored !== $entity) {
            throw new ClientGeneratedIdAlreadyExists($id);
        }

        $this->writeDeferred();
        $this->store->save($entity);

        return $entity;
    }

    public function update(string $type, object $entity): object
    {
        $this->writeDeferred();
        $this->store->save($entity);

        return $entity;
    }

    public function delete(string $type, object $entity): void
    {
        $this->store->remove($entity);
    }

    /**
     * Writes a declared `MorphToMany`'s link rows held on the parent from core's plan, through
     * core's in-memory reference, which also refuses a pass that would put two rows at one
     * position.
     */
    public function writeLinkRows(string $type, object $parent, MorphToMany $relation, LinkRowWritePlan $plan, bool $flush = true): object
    {
        $written = (new InMemoryLinkRows())->write($relation, $parent, $plan);
        \assert(\is_object($written));

        if ($flush) {
            $this->writeDeferred();
            $this->store->save($written);
        } else {
            $this->held[\spl_object_id($written)] = $written;
        }

        return $written;
    }

    /**
     * The in-memory store holds no column constraints, so a foreign key may always be cleared.
     */
    public function requiresForeignKey(string $relatedType, ForeignKey $foreignKey): bool
    {
        return false;
    }

    public function writeForeignKey(string $relatedType, ForeignKey $foreignKey, object $parent, mixed $parentKey, array $attach, array $detach): void
    {
        // A polymorphic foreign key keeps the parent in its type and id fields; the type is set
        // already, so the id takes the parent's key.
        $morph = $foreignKey->morphColumns();
        $column = $morph !== null ? $morph->id : $foreignKey->column;
        foreach ($detach as $row) {
            Accessor::set($row, $column, null);
            $this->store->save($row);
        }
        foreach ($attach as $row) {
            Accessor::set($row, $column, $foreignKey->isRelation() && $morph === null ? $parent : $parentKey);
            $this->store->save($row);
        }
    }

    public function mutateRelationship(
        string $type,
        object $entity,
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        bool $flush = true,
    ): object {
        $property = $relation->column() ?? $relation->name();
        $fallbackType = $relation->relatedTypes()[0] ?? '';

        if ($linkage instanceof ToOneRelationship) {
            // Replace (or, when the linkage is empty, clear) the to-one reference. A
            // polymorphic to-one resolves the member by its OWN linkage type, not the
            // relation's first declared type.
            $identifier = $linkage->resourceIdentifier;
            $related = $identifier?->id !== null
                ? $this->resolveRelated($this->linkageType($identifier, $fallbackType), $identifier->id)
                : null;
            // A MorphTo identified by columns reads its pair from them, so the write sets them.
            $columns = $relation instanceof MorphTo ? $relation->identifierColumns() : null;
            if ($columns !== null) {
                Accessor::set($entity, $columns->type, $related !== null && $identifier !== null ? $columns->storedValueFor($this->linkageType($identifier, $fallbackType)) : null);
                // The pair holds the wire id, which keys the target in its store.
                Accessor::set($entity, $columns->id, $related !== null && $identifier !== null ? $identifier->id : null);
            } else {
                $entity->{$property} = $related;
            }
        } else {
            $current = $this->currentList($entity, $property);
            $entity->{$property} = $this->applyToMany($entity, $property, $fallbackType, $linkage, $mode);
            $this->writePositions($relation, $current, $entity->{$property}, $mode);
            if ($relation instanceof BelongsToMany) {
                $this->writePivotRows($entity, $relation, $linkage, $entity->{$property}, $mode);
            }
        }

        if ($flush) {
            $this->writeDeferred();
            $this->store->save($entity);
        } else {
            $this->held[\spl_object_id($entity)] = $entity;
        }

        return $entity;
    }

    /**
     * The witness has no foreign keys, so a has-one/has-many member's owner is any other
     * stored parent whose property holds it.
     */
    public function currentOwners(string $type, object $parent, RelationInterface $relation, ToOneRelationship|ToManyRelationship $linkage): array
    {
        $exclusive = $relation instanceof HasOne || ($relation instanceof HasMany && !$relation instanceof BelongsToMany);
        if (!$exclusive) {
            return [];
        }

        $fallbackType = $relation->relatedTypes()[0] ?? '';
        $identifiers = $linkage instanceof ToOneRelationship
            ? ($linkage->resourceIdentifier !== null ? [$linkage->resourceIdentifier] : [])
            : $linkage->resourceIdentifiers;
        $incoming = [];
        foreach ($identifiers as $identifier) {
            if ($identifier->id !== null) {
                $incoming[$identifier->id] = $this->linkageType($identifier, $fallbackType);
            }
        }

        $property = $relation->column() ?? $relation->name();
        $parentId = $this->store->idOf($parent);
        $owners = [];
        $placed = [];
        foreach ($this->store->all() as $candidate) {
            $isParent = $candidate === $parent || ($parentId !== null && $this->store->idOf($candidate) === $parentId);

            /** @var mixed $held */
            $held = $candidate->{$property} ?? null;
            $members = \is_iterable($held) ? [...$held] : [$held];
            foreach ($members as $member) {
                if (!\is_object($member) || !isset($incoming[$this->idOf($member)])) {
                    continue;
                }
                $placed[$this->idOf($member)] = true;
                if (!$isParent) {
                    $owners[] = ['memberType' => $incoming[$this->idOf($member)], 'member' => $member, 'ownerType' => $this->type, 'owner' => $candidate];
                }
            }
        }

        // A member no stored parent holds has no owner, so the handler checks it alone.
        foreach ($incoming as $id => $memberType) {
            $member = isset($placed[(string) $id]) ? null : $this->resolveRelated($memberType, (string) $id);
            if ($member !== null) {
                $owners[] = ['memberType' => $memberType, 'member' => $member, 'ownerType' => null, 'owner' => null];
            }
        }

        return $owners;
    }

    /**
     * Computes the new to-many object list for `$mode`: replace sets the whole resolved list,
     * add appends the resolved members (idempotent on id), remove subtracts the linkage ids
     * from the current list. Each member resolves by its OWN linkage type (polymorphic safe),
     * falling back to the relation's first declared type.
     *
     * @return list<object>
     */
    private function applyToMany(
        object $entity,
        string $property,
        string $fallbackType,
        ToManyRelationship $linkage,
        Mode $mode,
    ): array {
        // A remove also matches the members its ids resolve to, whose own id may be held in
        // another form than the wire's, such as a UUID object behind an encoder.
        $resolved = [];
        foreach ($mode !== Mode::Remove || $this->relatedResolver !== null ? $linkage->resourceIdentifiers : [] as $identifier) {
            if ($identifier->id === null) {
                continue;
            }
            $related = $this->resolveRelated($this->linkageType($identifier, $fallbackType), $identifier->id);
            if ($related !== null) {
                $resolved[StoredIdForms::comparable($this->idOf($related))] = $related;
            }
        }

        if ($mode === Mode::Remove) {
            $remove = [];
            foreach ($linkage->getResourceIdentifierIds() as $id) {
                if ($id !== null) {
                    $remove[StoredIdForms::comparable($id)] = true;
                }
            }

            return \array_values(\array_filter(
                $this->currentList($entity, $property),
                fn(object $member): bool => !isset($remove[StoredIdForms::comparable($this->idOf($member))]) && !\in_array($member, $resolved, true),
            ));
        }

        if ($mode === Mode::Replace) {
            return \array_values($resolved);
        }

        // Mode::Add — append the resolved members, deduplicating on id so add is idempotent
        // (an already-present member is not duplicated).
        $next = [];
        foreach ($this->currentList($entity, $property) as $member) {
            $next[StoredIdForms::comparable($this->idOf($member))] = $member;
        }
        foreach ($resolved as $id => $member) {
            if (!\in_array($member, $next, true)) {
                $next[$id] = $member;
            }
        }

        return \array_values($next);
    }

    /**
     * Writes the positions of a to-many positioned with `positionedBy()` onto its members: a
     * replace gives each its index, an add appends the new ones after the highest position, and
     * a remove leaves gaps. A pivot position has no row here, the in-memory pivot boundary.
     *
     * @param list<object> $current the members before the write
     * @param list<object> $next    the members after it, in linkage order
     */
    private function writePositions(RelationInterface $relation, array $current, array $next, Mode $mode): void
    {
        if ($mode === Mode::Remove || $relation instanceof PivotRelationInterface) {
            // A pivot relation's positions live on its pivot rows.
            return;
        }

        $container = Container::getInstance();
        $column = PositionColumn::of($relation, $container->bound(IdEncoderResolver::class) ? $container->make(IdEncoderResolver::class) : null);
        if ($column === null) {
            return;
        }

        $byId = [];
        foreach ($next as $member) {
            $byId[$this->idOf($member)] = $member;
        }

        if ($mode === Mode::Replace) {
            $positions = Positions::forReplace(\array_keys($byId));
        } else {
            $held = [];
            foreach ($current as $member) {
                $at = Accessor::get($member, $column);
                $held[$this->idOf($member)] = \is_numeric($at) ? (int) $at : 0;
            }
            $positions = Positions::forAdd($held, \array_keys($byId));
        }

        foreach ($positions as $id => $at) {
            Accessor::set($byId[(string) $id], $column, $at);
        }
    }

    /**
     * Writes the pivot rows of a `belongsToMany` that stores pivot fields, as a database join
     * would hold them: a member that stays keeps its row, with the writable fields its
     * `meta.pivot` sends updated; a new member gets a row of the fields writable on create;
     * a member that leaves loses its row. A relation positioned by a pivot field gives each
     * row its position, as a replace or an add places the member.
     *
     * @param list<object> $members the parent's members after the write, in linkage order
     */
    private function writePivotRows(object $parent, BelongsToMany $relation, ToManyRelationship $linkage, array $members, Mode $mode): void
    {
        $position = PositionColumn::of($relation);
        if ($relation->storedPivotFields() === [] && $position === null) {
            return;
        }

        $storage = $relation->column() ?? $relation->name();
        // The rows live in this persister's store, which its transactions snapshot; writing
        // them makes it the store readers find the parent's rows in.
        $store = $this->store;
        $held = $store->pivotRows($parent, $storage);

        $sent = [];
        foreach ($linkage->resourceIdentifiers as $identifier) {
            $pivot = $identifier->id !== null ? ($identifier->meta['pivot'] ?? []) : null;
            if (\is_array($pivot)) {
                $sent[StoredIdForms::comparable($identifier->id ?? '')] = $pivot;
            }
        }

        $rows = [];
        foreach ($members as $member) {
            // Keyed by the id the member's own store keys it by, the wire id a linkage names.
            $key = StoredIdForms::comparable(InMemoryStore::holding($member)?->idOf($member) ?? $this->idOf($member));
            $creating = !isset($held[$key]);
            $row = $held[$key] ?? [];
            foreach ($mode === Mode::Remove ? [] : $relation->writablePivotFields($creating) as $field) {
                $values = $sent[$key] ?? [];
                if (\array_key_exists($field->name(), $values)) {
                    $row[$field->column() ?? $field->name()] = $field instanceof AbstractFieldValue
                        ? $field->castWireValueFor($values[$field->name()], $creating)
                        : $field->castWireValue($values[$field->name()]);
                }
            }
            $rows[$key] = $row;
        }

        if ($position !== null && $mode !== Mode::Remove) {
            $at = [];
            foreach ($held as $key => $row) {
                $at[(string) $key] = \is_numeric($row[$position] ?? null) ? (int) $row[$position] : 0;
            }
            $order = \array_map(\strval(...), \array_keys($rows));
            $placed = $mode === Mode::Replace ? Positions::forReplace($order) : $at + Positions::forAdd($at, $order);
            foreach ($placed as $key => $value) {
                if (isset($rows[(string) $key])) {
                    $rows[(string) $key][$position] = $value;
                }
            }
        }

        $store->writePivotRows($parent, $storage, $rows);
    }

    /**
     * The parent's current to-many member list, normalised to a list of objects.
     *
     * @return list<object>
     */
    private function currentList(object $entity, string $property): array
    {
        $current = $entity->{$property} ?? [];

        return \array_values(\array_filter(
            \is_iterable($current) ? [...$current] : [],
            static fn(mixed $member): bool => \is_object($member),
        ));
    }

    /**
     * The related JSON:API type for a linkage member: its own `type` when present (so a
     * polymorphic member resolves to the right store), else the relation's first declared
     * related type.
     */
    private function linkageType(ResourceIdentifier $identifier, string $fallbackType): string
    {
        return $identifier->type !== '' ? $identifier->type : $fallbackType;
    }

    private function resolveRelated(string $relatedType, string $id): ?object
    {
        if ($this->relatedResolver === null) {
            throw new \LogicException(\sprintf(
                'The %s for type "%s" cannot resolve a related object: construct it with a related-object '
                . 'resolver to mutate relationships through it.',
                self::class,
                $this->type,
            ));
        }

        // A uuid-like id names the object whichever case it is held under.
        foreach (StoredIdForms::forms(null, [$id]) as $form) {
            $related = \is_string($form) ? ($this->relatedResolver)($relatedType, $form) : null;
            if ($related !== null) {
                return $related;
            }
        }

        return null;
    }

    /**
     * The JSON:API id of a stored related object — read off its public `id` member, the same
     * shape the seed objects use.
     */
    private function idOf(object $member): string
    {
        /** @var mixed $id */
        $id = $member->id ?? null;

        return \is_scalar($id) ? (string) $id : \spl_object_hash($member);
    }
}
