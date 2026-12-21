<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\WindowExecutor;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;

/**
 * Each playlist's favourites, read by a `queriedBy()` closure as stored pairs holding each
 * member's primary key, which in memory is its rendered id.
 */
final class AkFavourites
{
    /**
     * Pairs a test adds, by playlist, beside the seeded ones.
     *
     * @var array<int|string, list<array{string, string}>>
     */
    public static array $extra = [];

    /**
     * @return CollectionResult<IdentifiedMember>
     */
    public static function page(mixed $playlist, LinkRowQuery $query): CollectionResult
    {
        $id = $playlist instanceof AkPlaylist ? (string) $playlist->id : ($playlist instanceof AkPlaylistRecord ? $playlist->id : '');
        $memory = config('alternate_keys.store') === 'memory';
        $pairs = [...($id === '1' ? [['ak-artists', '1'], ['ak-albums', '2'], ['ak-artists', '3']] : []), ...self::$extra[$id] ?? []];

        $members = [];
        foreach ($pairs as [$type, $key]) {
            $members[] = IdentifiedMember::of([$type, $memory ? AkFixtures::wireId($type, $key) ?? $key : $key]);
        }
        $slice = static fn(int $offset, int $limit): array => \array_slice($members, $offset, $limit);

        return (new WindowExecutor())->run($query->window, $query->countable, all: static fn(): array => $members, count: static fn(): int => \count($members), page: $slice, probe: $slice);
    }
}
