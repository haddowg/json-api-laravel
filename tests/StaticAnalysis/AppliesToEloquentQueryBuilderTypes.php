<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\StaticAnalysis;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Filter\PresenceTriggeredFilter;
use haddowg\JsonApi\Resource\Filter\WhereMatches;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\AppliesToEloquentQueryBuilder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Never executed. phpstan-hooks.neon analyses it with PHPStan's default settings and
 * larastan, as an application would, so a self-applying filter can't be implemented as
 * documented, on its own and as a child of a WhereMatches, without the `composer phpstan`
 * run failing.
 *
 * @implements AppliesToEloquentQueryBuilder<HookAlbum>
 */
final readonly class AppliesToEloquentQueryBuilderTypes implements AppliesToEloquentQueryBuilder, PresenceTriggeredFilter
{
    public function __construct(private string $key = 'withChildren') {}

    public function key(): string
    {
        return $this->key;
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
        $query->whereHas('children', static function (Builder $children): void {
            $children->where('name', '<>', 'draft');
        });
    }

    /**
     * A resource declaring it, and toggling it with a WhereMatches.
     */
    public static function resource(): AbstractResource
    {
        return new class extends AbstractResource {
            public static string $type = 'albums';

            public function fields(): array
            {
                return [Id::make()];
            }

            public function filters(): array
            {
                return [
                    new AppliesToEloquentQueryBuilderTypes(),
                    WhereMatches::make('hasChildren', [new AppliesToEloquentQueryBuilderTypes('children')]),
                ];
            }
        };
    }
}
