<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\Mutations;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * The **writable** `authors` resource: the target of the posts' owner-side to-ones and the
 * parent of the inverse-FK `posts` to-many — the HasMany mutation arm (an FK-move on the
 * Eloquent provider, a parent-list-set on the in-memory witness). `hookedPosts` are the posts
 * again, written by a fill hook that records each call and moves nothing.
 */
#[AsJsonApiResource]
final class AuthorResource extends AbstractResource
{
    use DiscriminatesFeatureMember;

    public static string $type = 'authors';

    /**
     * Each `hookedPosts` fill hook call, as the sent ids.
     *
     * @var list<list<string|null>>
     */
    public static array $fills = [];

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name')->required(),
            HasMany::make('posts', 'posts'),
            HasMany::make('hookedPosts', 'posts')->storedAs('posts')
                ->fillUsing(static function (mixed $author, mixed $linkage): mixed {
                    \assert($linkage instanceof ToManyRelationship);
                    self::$fills[] = $linkage->getResourceIdentifierIds();

                    return $author;
                }),
        ];
    }
}
