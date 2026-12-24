<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany as PivotRelation;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApiLaravel\Eloquent\BinaryUuidEncoder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;

/**
 * The Eloquent relation behind a `BelongsToMany` declared with `inverseOf()`: the owners whose
 * link rows point at a member, built from the forward relation's link-row fields rather than
 * from a method of the member's model.
 *
 * It is a `belongsToMany` whose join table is the link-row model's table, so every read of a
 * pivot relation runs over it unchanged. It differs in which rows it joins:
 *
 *  - the type column holds any stored value of the member's type and the id column any form of
 *    its key, so the morph map plays no part;
 *  - of several rows linking one owner to one member, only the one with the lowest key is
 *    joined, chosen before any filter, order or page applies;
 *  - the owner model's global scopes apply to the query and the row model's to the rows.
 *
 * Its pivot is the link-row model itself, holding every column of the row.
 *
 * @internal
 *
 * @extends BelongsToMany<Model, Model>
 */
final class InverseLinkRowRelation extends BelongsToMany
{
    /**
     * The name a parent copy holds the loaded owners under, apart from any relation method of
     * its model.
     */
    private const string LOADED_AS = 'jsonapi_inverse_';

    /**
     * The position in the matched page of the parent each stored form of a key names, by the
     * form as it compares.
     *
     * @var array<array-key, int>
     */
    private array $parentOf = [];

    /**
     * @var Expression<float|int|literal-string>|string|null
     */
    private Expression|string|null $partition = null;

    /**
     * Whether {@see $partition} names each parent by its position rather than by its key.
     */
    private bool $byPosition = false;

    /**
     * @param Builder<Model> $query
     */
    private function __construct(
        Builder $query,
        Model $parent,
        private readonly InverseLinkRows $rows,
        private readonly Model $row,
        string $ownerForeignKey,
        string $memberKey,
        string $ownerKey,
        private readonly ?IdEncoderInterface $encoder,
    ) {
        parent::__construct($query, $parent, $row->getTable(), $rows->idField(), $ownerForeignKey, $memberKey, $ownerKey);
    }

    public static function isFor(RelationInterface $relation): bool
    {
        return $relation instanceof PivotRelation && $relation->isInverse();
    }

    /**
     * The name `$relation`'s owners are held under on a parent copy.
     */
    public static function loadedAs(RelationInterface $relation): string
    {
        return self::LOADED_AS . $relation->name();
    }

    /**
     * The relation from `$member` to its owners, narrowed to `$member`'s rows unless built
     * under `Relation::noConstraints()`.
     *
     * @param class-string<Model>|null $ownerClass     the model serving the owner type, the one the row's `belongsTo` reaches by default
     * @param AbstractResource|null    $memberResource the resource serving the member's type
     *
     * @throws \LogicException when `$relation` is no bound inverse, or its rows are no Eloquent model with a `belongsTo` owner
     */
    public static function of(PivotRelation $relation, Model $member, ?string $ownerClass, ?AbstractResource $memberResource): self
    {
        $rows = $relation->inverseLinkRows();
        $row = $rows !== null ? self::rowModel($rows) : null;
        $owner = $rows !== null && $row !== null ? self::ownerOf($row, $rows) : null;
        if ($rows === null || $row === null || $owner === null) {
            throw new \LogicException(\sprintf('The Eloquent provider cannot read the relation "%s": %s', $relation->name(), $rows === null ? 'it was not declared with inverseOf().' : self::unreadable($rows)));
        }
        $ownerClass ??= $owner->getRelated()::class;

        $id = AlternateKeys::idOf($memberResource);
        $key = $rows->storesAlternateKeys() ? AlternateKeys::alternateColumn($member, $id) : null;

        return new self(
            (new $ownerClass())->newQuery(),
            $member,
            $rows,
            $row,
            $owner->getForeignKeyName(),
            $key ?? $member->getKeyName(),
            $owner->getOwnerKeyName(),
            $id?->encoder(),
        );
    }

    /**
     * Why Eloquent can't read the owners of `$rows`, or `null` when it can.
     *
     * @param class-string<Model>|null $ownerClass the model serving the owner type
     */
    public static function unreadable(InverseLinkRows $rows, ?string $ownerClass = null): ?string
    {
        $row = self::rowModel($rows);
        if ($row === null) {
            return \sprintf('its link rows are %s, which is not an Eloquent model.', $rows->through());
        }
        if ($row->getKeyName() === '') {
            return \sprintf('its link-row model %s has no primary key, which decides which of several rows linking one pair counts.', $row::class);
        }

        $owner = self::ownerOf($row, $rows);
        if ($owner === null) {
            return \sprintf('"%s", the owner field of its link rows, is not a belongsTo relation of %s, so the rows have no single owner to join.', $rows->ownerField(), $row::class);
        }
        if ($ownerClass !== null && !\is_a($ownerClass, $owner->getRelated()::class, true) && !\is_a($owner->getRelated()::class, $ownerClass, true)) {
            return \sprintf('%s::%s() belongs to %s, but the type "%s" is served by %s.', $row::class, $rows->ownerField(), $owner->getRelated()::class, $rows->ownerType, $ownerClass);
        }

        return null;
    }

    /**
     * A new instance of the model of `$rows`, or `null` when they are no Eloquent model.
     */
    public static function rowModel(InverseLinkRows $rows): ?Model
    {
        $class = $rows->through();

        return \is_a($class, Model::class, true) ? new $class() : null;
    }

    /**
     * @return BelongsTo<Model, Model>|null
     */
    private static function ownerOf(Model $row, InverseLinkRows $rows): ?BelongsTo
    {
        $owner = EloquentDataProvider::belongsToOf($row, $rows->ownerField());

        return $owner instanceof MorphTo ? null : $owner;
    }

    protected function addWhereConstraints()
    {
        $this->narrowTo([$this->parent]);

        return $this;
    }

    /**
     * @param array<array-key, Model> $models
     */
    public function addEagerConstraints(array $models): void
    {
        $this->narrowTo(\array_values($models));
    }

    /**
     * Keeps one link row per owner and parent of `$parents`: the row with the lowest key among
     * those holding a form of the parent's key under a stored value of its type.
     *
     * @param list<Model> $parents
     */
    private function narrowTo(array $parents): void
    {
        $forms = [];
        $split = $folded = false;
        $family = $this->idFamily();
        $this->parentOf = [];
        $byParent = [];
        foreach ($parents as $position => $parent) {
            $distinct = [];
            foreach ($this->formsOf($parent) as $form) {
                if (!ForeignKeyScope::holds($family, $form)) {
                    continue;
                }
                $compared = StoredIdForms::comparable($form);
                $distinct[$compared] = true;
                $folded = $folded || ($family !== 'uuid' && $compared !== $form);
                $this->parentOf[$compared] ??= $position;
                $forms[$form] = $form;
                $byParent[$position][] = $form;
            }
            $split = $split || \count($distinct) > 1;
        }

        $id = $this->getQualifiedForeignPivotKeyName();
        $grammar = $this->query->getQuery()->getGrammar();
        $this->byPosition = $split;
        $this->partition = match (true) {
            $split => $this->positionOf($grammar->wrap($id), $byParent),
            $folded => new Expression('LOWER(' . $grammar->wrap($id) . ')'),
            default => $id,
        };

        $rowKey = $this->row->getQualifiedKeyName();
        $owned = $this->row->newQuery()
            ->whereIn($this->row->qualifyColumn($this->rows->typeField()), $this->rows->storedTypes())
            ->whereIn($id, \array_values($forms))
            ->groupBy($this->getQualifiedRelatedPivotKeyName(), $this->partition)
            ->toBase();

        // PostgreSQL has no min() of a uuid, whose text sorts as it does.
        $uuid = StoredKey::columnFamily($this->row, $this->row->getKeyName(), $this->table) === 'uuid';
        $read = $uuid ? 'CAST(' . $grammar->wrap($rowKey) . ' AS TEXT)' : $grammar->wrap($rowKey);
        $this->query->whereIn($uuid ? new Expression($read) : $rowKey, $owned->select([new Expression('min(' . $read . ')')]));
    }

    /**
     * What a joined row's parent compares as in SQL, to partition a window or group a count by.
     *
     * @return Expression<float|int|literal-string>|string
     */
    public function partition(): Expression|string
    {
        return $this->partition ?? $this->getQualifiedForeignPivotKeyName();
    }

    /**
     * The position among the narrowed parents of the one {@see partition()}'s value names.
     */
    public function positionOfPartition(mixed $value): ?int
    {
        $compared = StoredKey::comparable($value);
        if ($compared === null) {
            return null;
        }

        return $this->byPosition ? (int) $compared : $this->parentOf[StoredIdForms::comparable($compared)] ?? null;
    }

    /**
     * The SQL naming each parent by its position, for parents whose stored forms differ beyond
     * case. The forms are written into the statement, since a partition binds no values.
     *
     * @param array<int, list<string>> $forms
     *
     * @return Expression<float|int|literal-string>
     */
    private function positionOf(string $column, array $forms): Expression
    {
        $connection = $this->row->getConnection();
        $sql = 'CASE';
        foreach ($forms as $position => $ofParent) {
            $literals = \array_map(static function (string $form) use ($connection): string {
                $binary = \str_contains($form, "\0") || \preg_match('//u', $form) !== 1;
                $literal = $connection->escape($form, $binary);

                // A blob literal never equals a text column on SQLite.
                return $binary && $connection->getDriverName() === 'sqlite' ? 'CAST(' . $literal . ' AS TEXT)' : $literal;
            }, $ofParent);
            $sql .= \sprintf(' WHEN %s IN (%s) THEN %d', $column, \implode(', ', $literals), $position);
        }


        return new Expression($sql . ' END');
    }

    /**
     * Every form a link row may hold `$member`'s key in, as text: as stored, as its cast reads
     * it, encoded, and in either case when uuid-shaped.
     *
     * @return list<string>
     */
    private function formsOf(Model $member): array
    {
        $forms = [];
        foreach ([StoredKey::on($member, $this->parentKey), $member->getAttribute($this->parentKey)] as $key) {
            $compared = StoredKey::comparable($key);
            if ($compared === null) {
                continue;
            }
            foreach ($this->rows->keyForms(\is_int($key) ? $key : $compared) as $form) {
                $form = StoredKey::comparable($form);
                if ($form !== null) {
                    $forms[$form] = $form;
                }
            }
        }

        return \array_values($forms);
    }

    /**
     * @return 'int'|'uuid'|'text'
     */
    private function idFamily(): string
    {
        return StoredKey::columnFamily($this->row, $this->rows->idField(), $this->table);
    }

    /**
     * Loads the owners keys first, each with its whole link row as its pivot.
     *
     * @param list<string>|string $columns ignored: a keys-first read loads whole rows
     *
     * @return EloquentCollection<int, Model>
     */
    public function get($columns = ['*'])
    {
        $builder = $this->query->select($this->related->qualifyColumn('*'));
        KeysFirst::ownJoins($builder);
        KeysFirst::selectPivot($builder, $this);

        return $this->related->newCollection(KeysFirst::of($builder, $this)->page());
    }

    /**
     * @param array<array-key, Model>        $models
     * @param EloquentCollection<int, Model> $results
     *
     * @return array<array-key, Model>
     */
    public function match(array $models, EloquentCollection $results, $relation)
    {
        $owners = [];
        foreach ($results as $owner) {
            $row = $owner->getRelation($this->accessor);
            $held = $row instanceof Model ? StoredKey::comparable(StoredKey::on($row, $this->rows->idField())) : null;
            $position = $held !== null ? $this->parentOf[StoredIdForms::comparable($held)] ?? null : null;
            if ($position !== null) {
                $owners[$position][] = $owner;
            }
        }

        foreach (\array_values($models) as $position => $model) {
            $model->setRelation($relation, $this->related->newCollection($owners[$position] ?? []));
        }

        return $models;
    }

    /**
     * The link-row model holding `$attributes`, in place of Eloquent's own pivot.
     *
     * @param array<string, mixed> $attributes
     */
    public function newPivot(array $attributes = [], $exists = false)
    {
        $row = $this->row->newInstance([], $exists);

        return $row->setRawAttributes($attributes, true);
    }

    public function getPivotClass()
    {
        return $this->row::class;
    }

    /**
     * Keeps the rows of `$members` that `$inner`'s owners link, or with `$not` the others: an
     * `EXISTS` over the rows holding a member's key and, for a type whose ids are encoded, the
     * members whose wire id a row holds. SQL can't decode one, so those ids are read first.
     *
     * @param Builder<Model>                         $members
     * @param (\Closure(Builder<Model>): mixed)|null $inner narrows the owners, under their global scopes
     */
    public function whereLinked(Builder $members, ?\Closure $inner, bool $not): void
    {
        $owners = $this->linkingOwners($members);
        if ($inner !== null) {
            // Grouped as Eloquent groups a scope's conditions, and run once for both queries.
            $owners->withGlobalScope('jsonapi_owner_filter', $inner);
        }

        $linking = $owners->toBase();
        $encoded = $this->keysHeldEncoded($linking);
        $this->compareMember($holding = clone $linking);

        $key = $this->getQualifiedParentKeyName();
        if ($encoded === []) {
            $members->addWhereExistsQuery($holding, 'and', $not);
        } elseif ($not) {
            // A member without the alternate key is linked by nothing, and `NOT IN` drops a null.
            $members->addWhereExistsQuery($holding, 'and', true)
                ->where(static fn(Builder $query): Builder => $query->whereNotIn($key, $encoded)->orWhereNull($key));
        } else {
            $members->where(static fn(Builder $query): Builder => $query->addWhereExistsQuery($holding)->orWhereIn($key, $encoded));
        }
    }

    /**
     * The owners with a link row holding the outer row's key, which leaves out a row holding
     * its wire id: {@see whereLinked()} finds both.
     *
     * @param Builder<Model> $query
     * @param Builder<Model> $parentQuery
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $owners = $this->linkingOwners($parentQuery, $query)->select($columns);
        $this->compareMember($owners->getQuery());

        return $owners;
    }

    /**
     * The owners joined to every link row of the member's type, whichever member it names.
     * Several rows linking one pair need no choosing between, since nothing reads their pivot.
     *
     * @param Builder<Model>      $members the query of the members, whose table the owners' may share
     * @param Builder<Model>|null $owners
     *
     * @return Builder<Model>
     */
    private function linkingOwners(Builder $members, ?Builder $owners = null): Builder
    {
        $owners ??= $this->related->newQueryWithoutRelationships();
        if ($members->getQuery()->from == $owners->getQuery()->from) {
            $hash = $this->getRelationCountHash();
            $owners->from($this->related->getTable() . ' as ' . $hash);
            $this->related->setTable($hash);
        }
        $this->performJoin($owners);

        $owners->whereIn($this->row->qualifyColumn($this->rows->typeField()), $this->rows->storedTypes());
        if ($this->row->getGlobalScopes() !== []) {
            $key = $this->row->getQualifiedKeyName();
            $owners->whereIn($key, $this->row->newQuery()->select($key)->toBase());
        }

        return $owners;
    }

    /**
     * The keys of the members whose wire id a row of `$linking` holds. A type with no encoder,
     * or whose encoded form SQL writes itself, needs no query. An id equal to a member's key is
     * that key, and one that decodes to nothing names no member.
     *
     * @return list<string|int>
     */
    private function keysHeldEncoded(QueryBuilder $linking): array
    {
        $connection = $this->row->getConnection();
        $id = $this->getQualifiedForeignPivotKeyName();
        if ($this->encoder === null || ($this->encoder instanceof BinaryUuidEncoder && BinaryUuidText::sql($connection, $connection->getQueryGrammar()->wrap($id)) !== null)) {
            return [];
        }

        $held = (clone $linking)->select($id)->distinct()->whereNotNull($id)
            ->whereNotExists(fn(QueryBuilder $query) => $this->memberHolding($query));

        $keys = [];
        foreach ($held->pluck($this->rows->idField()) as $wire) {
            $decoded = \is_string($wire) || \is_int($wire) ? $this->encoder->decode((string) $wire) : null;
            if ($decoded === null || \strcasecmp($this->encoder->encode($decoded), (string) $wire) !== 0) {
                continue;
            }
            foreach (StoredIdForms::forms(null, [StoredKey::of($this->parent, $this->parentKey, $decoded)]) as $key) {
                if ((\is_string($key) || \is_int($key)) && $this->canHoldKey($key)) {
                    $keys[$key] = $key;
                }
            }
        }

        return \array_values($keys);
    }

    /**
     * Selects the member whose key the outer link row holds, whatever scope hides it.
     */
    private function memberHolding(QueryBuilder $query): void
    {
        $alias = 'jsonapi_member';
        $grammar = $query->getGrammar();
        $driver = $this->row->getConnection()->getDriverName();
        $id = $grammar->wrap($this->getQualifiedForeignPivotKeyName());
        $key = $grammar->wrap($alias . '.' . $this->parentKey);
        $query->selectRaw('1')->from($this->memberTable(), $alias);

        if ($driver === 'pgsql') {
            $native = $this->idFamily() === StoredKey::columnFamily($this->parent, $this->parentKey, $this->memberTable());
            $query->whereRaw($native ? $key . ' = ' . $id : 'CAST(' . $key . ' AS TEXT) = CAST(' . $id . ' AS TEXT)');
        } elseif (\in_array($driver, ['mysql', 'mariadb'], true) && $this->integerKey()) {
            $query->whereRaw(self::digits($id))->whereRaw($key . ' = CAST(' . $id . ' AS SIGNED)');
        } else {
            $query->whereRaw($key . ' = ' . $id);
        }
    }

    /**
     * SQL testing that a text column holds an integer as MySQL writes one, which compares a
     * text column with an integer key by its leading digits alone.
     */
    private static function digits(string $column): string
    {
        return $column . " REGEXP '^(0|-?[1-9][0-9]*)$'";
    }

    /**
     * Whether the member's key column can hold `$key`, which PostgreSQL refuses to compare
     * with a value of another kind.
     */
    private function canHoldKey(string|int $key): bool
    {
        if ($this->integerKey()) {
            return \filter_var($key, \FILTER_VALIDATE_INT) !== false;
        }

        return StoredKey::columnFamily($this->parent, $this->parentKey, $this->memberTable()) !== 'uuid' || StoredIdForms::isUuidLike((string) $key);
    }

    /**
     * The member model's own table, which a query of one type inside itself renames.
     */
    private function memberTable(): string
    {
        return (new ($this->parent::class)())->getTable();
    }

    private function integerKey(): bool
    {
        return $this->parentKey === $this->parent->getKeyName()
            ? $this->parent->getKeyType() === 'int'
            : \in_array($this->parent->getCasts()[$this->parentKey] ?? null, ['int', 'integer'], true);
    }

    /**
     * Compares the id column with the outer row's key in each form SQL can write: the key
     * itself, a uuid-shaped one in either case, and a binary uuid as text.
     */
    private function compareMember(QueryBuilder $query): void
    {
        $grammar = $query->getGrammar();
        $connection = $this->row->getConnection();
        $postgres = $connection->getDriverName() === 'pgsql';
        $id = $grammar->wrap($this->getQualifiedForeignPivotKeyName());
        $key = $grammar->wrap($this->getQualifiedParentKeyName());
        $family = $this->idFamily();

        if ($this->encoder instanceof BinaryUuidEncoder && ($text = BinaryUuidText::sql($connection, $key)) !== null) {
            $query->whereRaw(\sprintf('%s in (%s)', $id, \implode(', ', [$text, 'UPPER(' . $text . ')', ...($postgres ? [] : [$key])])));

            return;
        }

        $integer = $this->integerKey();
        $sameNative = $postgres && $family !== 'text' && $family === StoredKey::columnFamily($this->parent, $this->parentKey, $this->parent->getTable());
        // PostgreSQL compares only columns of one kind, so two of differing kinds compare as text.
        // SQLite compares them as numbers, which leaves an index on the id column unused.
        $asText = ($postgres && !$sameNative) || ($connection->getDriverName() === 'sqlite' && $integer && $family === 'text');
        $read = $asText ? 'CAST(' . $key . ' AS TEXT)' : $key;
        $held = $postgres && !$sameNative && $family !== 'text' ? 'CAST(' . $id . ' AS TEXT)' : $id;
        $forms = [$read];
        if (!$integer && !$sameNative && !isset(\class_uses_recursive($this->parent)[HasUlids::class])) {
            foreach (['LOWER', 'UPPER'] as $case) {
                $forms[] = \sprintf("CASE WHEN %1\$s LIKE '________-____-____-____-____________' THEN %2\$s(%1\$s) ELSE %1\$s END", $read, $case);
            }
        }
        $query->whereRaw(\count($forms) === 1 ? $held . ' = ' . $read : \sprintf('%s in (%s)', $held, \implode(', ', $forms)));
        // A wire id such as `12-abc` isn't key 12.
        if ($this->encoder !== null && $integer && \in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->whereRaw(self::digits($id));
        }
    }
}
