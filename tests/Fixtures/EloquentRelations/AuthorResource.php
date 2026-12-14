<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\EloquentRelations;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * The `authors` resource for the Eloquent blog fixture — a leaf type and one member of a
 * {@see Post}'s polymorphic relations. Its object-aware
 * {@see DiscriminatesBlogMember::getType()} lets the morph resolver pick it for an
 * {@see Author} model.
 */
#[AsJsonApiResource(readOnly: true)]
final class AuthorResource extends AbstractResource
{
    use DiscriminatesBlogMember;

    public static string $type = 'authors';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('mentor', 'authors')->extractUsing(static fn(): mixed => null),
            BelongsTo::make('idol', 'authors')->extractUsing(static fn(): mixed => null),
            BelongsTo::make('fan', 'authors')->extractUsing(static fn(): mixed => null),
        ];
    }

    /**
     * Refused on an author's own endpoints, and on a post's `feature` when it is an author.
     */
    public function getExcludedIncludePaths(): array
    {
        return ['idol'];
    }
}
