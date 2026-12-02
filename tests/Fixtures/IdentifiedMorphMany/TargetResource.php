<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\IdentifiedMorphMany;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;

/**
 * The users again as `targets`, whose `options` are the companies a target may hold, paged by
 * {@see OptionCatalog} through queriedBy(). Only the relationship endpoint serves them; a write
 * records what it sent. `reachableOptions` reads the same catalog with its related endpoint
 * exposed.
 *
 * @internal
 */
final class TargetResource extends AbstractResource
{
    public static string $type = 'targets';

    public function fields(): array
    {
        // With `mtm.cursor`, `options` pages by its own cursor paginator, which fails the build.
        $options = MorphToMany::make('options', ['agencies', 'advertisers', 'publishers']);
        if (config('mtm.cursor') === true) {
            $options->paginate(CursorPaginator::make());
        }

        return [
            Id::make(),
            Str::make('name'),
            $options
                ->countable()
                ->queriedBy(static fn(mixed $target, LinkRowQuery $query): CollectionResult => OptionCatalog::page($query))
                ->fields(Str::make('label')->readOnly())
                ->withFilters(Where::make('search'), new AdvertiserFilter())
                ->withSorts(SortByField::make('label'))
                ->defaultSort(new SortDirective(SortByField::make('label'), false))
                ->withoutRelatedEndpoint()
                ->fillUsing(static function (mixed $target, mixed $linkage): mixed {
                    \assert($linkage instanceof ToManyRelationship);
                    $sent = [];
                    foreach ($linkage->resourceIdentifiers as $identifier) {
                        $sent[] = $identifier->type . ':' . $identifier->id;
                    }
                    OptionCatalog::$writes[] = $sent;

                    return $target;
                }),
            MorphToMany::make('reachableOptions', ['agencies', 'advertisers', 'publishers'])
                ->queriedBy(static fn(mixed $target, LinkRowQuery $query): CollectionResult => OptionCatalog::page($query))
                ->withFilters(new AdvertiserFilter())
                ->withSorts(SortByField::make('label')),
        ];
    }
}
