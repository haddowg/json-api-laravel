<?php

declare(strict_types=1);

namespace Workbench\App\QueryOrderedSorts;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentKeysetExpression;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\OrdersEloquentQueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Orders teams by an expression it builds itself, with no sort arm: their best member's
 * score, their tier, their points, their name, whether their points reach a bound floor, their
 * mentor's name, read through a join, or how many teams they mentor, a count over their own
 * table.
 *
 * @implements OrdersEloquentQueryBuilder<Model>
 */
final readonly class QueryTeamSort implements OrdersEloquentQueryBuilder
{
    /**
     * The points a team needs to count as strong, bound rather than written into the SQL.
     */
    private const int STRONG = 8;

    public function __construct(public string $key) {}

    public function key(): string
    {
        return $this->key;
    }

    public function orderExpression(Builder $query, string $name): EloquentKeysetExpression
    {
        $teams = $query->getModel()->getTable();

        return match ($this->key) {
            'topScore' => EloquentKeysetExpression::make(\sprintf('select max(%1$s.score) from score_members as %1$s where %1$s.score_team_id = %2$s.id', $name, $teams)),
            'tier' => EloquentKeysetExpression::make(\sprintf('CASE WHEN %1$s.base >= 10 THEN 2 WHEN %1$s.base < 10 THEN 1 END', $teams)),
            'points' => EloquentKeysetExpression::make(\sprintf('COALESCE(%1$s.bonus, %1$s.base)', $teams)),
            'label' => EloquentKeysetExpression::make(\sprintf('%s.name', $teams)),
            'strong' => EloquentKeysetExpression::make(\sprintf('CASE WHEN COALESCE(%1$s.bonus, %1$s.base) >= ? THEN 1 ELSE 0 END', $teams), [self::STRONG]),
            'mentorName' => $this->mentorName($query, $name),
            // Aliased, so the inner table doesn't hide the outer row it counts for.
            default => EloquentKeysetExpression::make(\sprintf('select count(*) from score_teams as %1$s where %1$s.mentor_id = %2$s.id', $name, $teams)),
        };
    }

    /**
     * The mentor's name, from the mentor's row joined under `$name`.
     *
     * @param Builder<Model> $query
     */
    private function mentorName(Builder $query, string $name): EloquentKeysetExpression
    {
        $teams = $query->getModel()->getTable();
        $query->leftJoin('score_teams as ' . $name, $name . '.id', '=', $teams . '.mentor_id');

        return EloquentKeysetExpression::make($name . '.name');
    }
}
