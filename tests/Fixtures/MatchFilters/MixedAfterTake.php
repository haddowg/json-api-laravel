<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApi\Resource\Filter\PresenceTriggeredFilter;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\AppliesToEloquentQueryBuilder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tracks mixed from a take after `$take`. It also joins their album with a bound condition,
 * so the query it adds to carries a join binding ahead of its own.
 *
 * @implements AppliesToEloquentQueryBuilder<Track>
 */
final readonly class MixedAfterTake implements AppliesToEloquentQueryBuilder, PresenceTriggeredFilter
{
    public function __construct(private int $take) {}

    public function key(): string
    {
        return 'mixedAfterTake';
    }

    public function constraints(): array
    {
        return [];
    }

    public function isPresenceTriggered(): bool
    {
        return true;
    }

    public function applyToQueryBuilder(Builder $query, mixed $value): void
    {
        $tracks = $query->getModel()->getTable();
        $query->leftJoin('mf_albums as mixed_albums', static function ($join) use ($tracks): void {
            $join->on('mixed_albums.id', '=', $tracks . '.album_id')->where('mixed_albums.title', '<>', 'Untitled');
        });
        $query->where($tracks . '.mix', '>', $this->take);
    }
}
