<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\StaticAnalysis;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentKeysetExpression;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\OrdersEloquentQueryBuilder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Never executed. phpstan-hooks.neon analyses it with PHPStan's default settings and
 * larastan, as an application would, so a self-applying sort can't be implemented as
 * documented without the `composer phpstan` run failing.
 *
 * @implements OrdersEloquentQueryBuilder<HookAlbum>
 */
final readonly class OrdersEloquentQueryBuilderTypes implements OrdersEloquentQueryBuilder
{
    public function __construct(private string $key = 'trackCount') {}

    public function key(): string
    {
        return $this->key;
    }

    public function orderExpression(Builder $query, string $name): EloquentKeysetExpression
    {
        $albums = $query->getModel()->getTable();

        return EloquentKeysetExpression::make(
            \sprintf('select count(*) from hook_album_tracks as %1$s where %1$s.hook_album_id = %2$s.id and %1$s.created_at >= ?', $name, $albums),
            [new \DateTimeImmutable('2020-01-01')],
        )->asNaiveDateTime();
    }

    /**
     * A resource declaring it, and ordering by it by default.
     */
    public static function resource(): AbstractResource
    {
        return new class extends AbstractResource {
            public static string $type = 'albums';

            public function fields(): array
            {
                return [Id::make()];
            }

            public function sorts(): array
            {
                return [new OrdersEloquentQueryBuilderTypes()];
            }

            public function defaultSort(): array
            {
                return [new SortDirective(new OrdersEloquentQueryBuilderTypes(), true)];
            }
        };
    }
}
