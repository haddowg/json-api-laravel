<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\EloquentRelations;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * The `tags` resource for the Eloquent blog fixture — a leaf type, the target of a
 * {@see Post}'s `tags` belongsToMany and the other member of its polymorphic relations. Its
 * object-aware {@see DiscriminatesBlogMember::getType()} lets the morph resolver pick it for
 * a {@see Tag} model.
 */
#[AsJsonApiResource(readOnly: true)]
final class TagResource extends AbstractResource
{
    use DiscriminatesBlogMember;

    public static string $type = 'tags';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('label')->sortable(),
            BelongsTo::make('owner', 'authors'),
            // Authors let `fan` be included, so a nested `feature.fan` is refused either way.
            BelongsTo::make('fan', 'authors')->cannotBeIncluded()->extractUsing(static fn(): mixed => null),
            BelongsTo::make('curator', 'authors')->extractUsing(static fn(): mixed => null),
        ];
    }

    /**
     * Tags declare no `mentor`, so this whitelist never judges it, on a mixed page or on a
     * tag that is a post's `feature`. It leaves out `curator`.
     */
    public function getAllowedIncludePaths(): array
    {
        return ['owner.mentor', 'fan'];
    }

    public function maxIncludeDepth(): int
    {
        return 1;
    }

    public function filters(): array
    {
        return [
            Where::make('label'),
        ];
    }
}
