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
     * The owners with a link row pointing at the row of `$parentQuery`, for an `EXISTS`: the
     * joined query with the id column compared with the outer row's key and the type column
     * with the stored values of its type. Several rows linking one pair need no choosing
     * between, since nothing reads their pivot.
     *
     * @param Builder<Model> $query
     * @param Builder<Model> $parentQuery
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $query->select($columns);
        if ($parentQuery->getQuery()->from == $query->getQuery()->from) {
            $hash = $this->getRelationCountHash();
            $query->from($this->related->getTable() . ' as ' . $hash);
            $this->related->setTable($hash);
        }
        $this->performJoin($query);

        $query->whereIn($this->row->qualifyColumn($this->rows->typeField()), $this->rows->storedTypes());
        $this->compareMember($query->getQuery());
        if ($this->row->getGlobalScopes() !== []) {
            $key = $this->row->getQualifiedKeyName();
            $query->whereIn($key, $this->row->newQuery()->select($key)->toBase());
        }

        return $query;
    }

    /**
     * Compares the id column with the outer row's key in each form SQL can write: the key
     * itself, and a uuid-shaped one in either case. A form only PHP can work out, an encoded
     * key or one behind a value-object cast, is paired with its key from the distinct ids the
     * rows hold, read first.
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

        $integer = $this->parentKey === $this->parent->getKeyName()
            ? $this->parent->getKeyType() === 'int'
            : \in_array($this->parent->getCasts()[$this->parentKey] ?? null, ['int', 'integer'], true);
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
        $same = \count($forms) === 1 ? $held . ' = ' . $read : \sprintf('%s in (%s)', $held, \implode(', ', $forms));

        $pairs = $this->pairsHeldInOtherForms();
        if ($pairs === []) {
            $query->whereRaw($same);

            return;
        }

        $text = $postgres ? 'CAST(' . $key . ' AS TEXT)' : $key;
        $heldText = $postgres && $family !== 'text' ? 'CAST(' . $id . ' AS TEXT)' : $id;
        $bindings = [];
        foreach ($pairs as $form => $memberKey) {
            \array_push($bindings, (string) $form, $memberKey);
        }
        // An id held in another form names its own key alone: MySQL compares a text column with
        // an integer key by the text's leading digits, so `12-abc` would also match key 12.
        $query->whereRaw(\sprintf('CASE %s%s ELSE %s END', $heldText, \str_repeat(\sprintf(' WHEN ? THEN %s = ?', $text), \count($pairs)), $same), $bindings);
    }

    /**
     * The key each stored id names when it isn't that key as stored, by the stored id.
     *
     * @return array<array-key, string>
     */
    private function pairsHeldInOtherForms(): array
    {
        if ($this->encoder === null && !StoredKey::castsValueObject($this->parent, $this->parentKey)) {
            return [];
        }

        $id = $this->getQualifiedForeignPivotKeyName();
        $pairs = [];
        foreach ($this->row->getConnection()->table($this->table)->whereIn($this->row->qualifyColumn($this->rows->typeField()), $this->rows->storedTypes())->whereNotNull($id)->distinct()->pluck($id) as $held) {
            if (!\is_string($held) && !\is_int($held)) {
                continue;
            }
            $wire = StoredIdForms::wireId($this->encoder, $held);
            $key = StoredKey::comparable($this->encoder !== null ? $this->encoder->decode($wire) : StoredKey::of($this->parent, $this->parentKey, $wire));
            if ($key !== null && StoredIdForms::comparable($key) !== StoredIdForms::comparable($held)) {
                $pairs[(string) $held] = $key;
            }
        }

        return $pairs;
    }
}
