<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

use haddowg\JsonApi\Collection\LinkRows\InMemoryInverseLinkRows;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\AlternateKeys;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\StoredKey;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads the relations declared with `inverseOf()` in memory: the owners whose stored link rows
 * point at a member, found by scanning every stored owner once per page of members.
 *
 * @internal
 */
final class InverseRelations
{
    /**
     * Whether `$relation` lists the owners of another type's link rows. No parent holds one, so
     * every read of it goes to the owner type's provider.
     *
     * @phpstan-assert-if-true =BelongsToMany $relation
     */
    public static function reads(RelationInterface $relation): bool
    {
        return $relation instanceof BelongsToMany && $relation->isInverse();
    }

    /**
     * Each of `$parents`' owners with the link row that lists it, by the parent's position.
     *
     * @param list<object>                       $parents
     * @param \Closure(string): iterable<mixed> $owners  every stored owner of a type
     *
     * @return array<int, list<IdentifiedMember>>
     */
    public static function members(Server $server, BelongsToMany $relation, array $parents, \Closure $owners, JsonApiRequestInterface $request): array
    {
        $rows = $relation->inverseLinkRows();
        \assert($rows !== null);

        $keys = [];
        foreach ($parents as $position => $parent) {
            $key = self::keyOf($server, $rows, $parent);
            if ($key !== null) {
                $keys[$position] = $key;
            }
        }

        $found = [];
        foreach ((new InMemoryInverseLinkRows($server, $owners, $request))->members($relation, \array_values($keys)) as $index => $members) {
            $found[\array_keys($keys)[$index]] = $members;
        }

        return $found + \array_fill_keys(\array_keys($parents), []);
    }

    /**
     * The stored values of the row listing `$member`, by pivot field name.
     *
     * @return array<string, mixed>
     */
    public static function storedPivot(BelongsToMany $relation, IdentifiedMember $member): array
    {
        $values = [];
        foreach ($relation->storedPivotFields() as $field) {
            $values[$field->name()] = Accessor::get($member->row, $field->column() ?? $field->name());
        }

        return $values;
    }

    /**
     * Reads the rows a relation the parent doesn't hold reaches, for core's in-memory filter
     * handler: an inverse relation's owners, or the rows of one read through a foreign key.
     * `null` for any other relation, which the handler reads off the row. `$type` is the type
     * the filter runs against. The owners a type's own provider narrows are asked of it.
     *
     * @return \Closure(mixed, string, ?RelationInterface): (list<mixed>|null)
     */
    public static function relationReader(DataProviderRegistry $providers, Server $server, string $type, JsonApiRequestInterface $request): \Closure
    {
        $foreignKeys = (new ForeignKeyReads($providers))->relationReader($server, $request);
        $owners = (new InMemoryInverseLinkRows($server, static function (string $ownerType) use ($providers, $request): iterable {
            $provider = $providers->forType($ownerType);

            return $provider instanceof InMemoryDataProvider
                ? $provider->store()->all()
                : $provider->fetchCollection($ownerType, new CollectionCriteria(new QueryParameters([], [], [], [], []), request: $request))->items;
        }, $request))->relationReader($type, static fn(string $memberType, mixed $row, InverseLinkRows $rows): string|int|\Stringable|null => \is_object($row) ? self::keyOf($server, $rows, $row) : null);

        return static fn(mixed $row, string $walked, ?RelationInterface $relation): ?array => $owners($row, $walked, $relation) ?? $foreignKeys($row, $walked, $relation);
    }

    /**
     * The key of `$member` a link row holds: a model's primary key as stored, unless the rows
     * hold the alternate key, and otherwise the value its `Id` reads.
     */
    private static function keyOf(Server $server, InverseLinkRows $rows, object $member): string|int|\Stringable|null
    {
        if ($member instanceof Model) {
            $id = $server->hasResourceFor($rows->memberType) ? AlternateKeys::idOf($server->resourceFor($rows->memberType)) : null;
            $key = StoredKey::on($member, ($rows->storesAlternateKeys() ? AlternateKeys::alternateColumn($member, $id) : null) ?? $member->getKeyName());
        } else {
            $key = ForeignKey::parentKey($server->serializerFor($rows->memberType), $member);
        }

        return \is_string($key) || \is_int($key) || $key instanceof \Stringable ? $key : null;
    }
}
