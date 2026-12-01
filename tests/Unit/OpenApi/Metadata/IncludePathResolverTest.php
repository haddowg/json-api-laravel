<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\OpenApi\Metadata;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\OpenApi\Metadata\IncludePathResolver;
use haddowg\JsonApiLaravel\Server\TypeMetadataResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IncludePathResolver::class)]
final class IncludePathResolverTest extends TestCase
{
    #[Test]
    public function anExcludedPathAndEverythingBelowItIsNotAdvertised(): void
    {
        // editor.company sits below the excluded editor, so it goes too.
        self::assertEqualsCanonicalizing(
            ['author', 'author.company', 'comments'],
            $this->pathsFor('guarded-articles', IncGuardedArticle::class),
        );
    }

    #[Test]
    public function anExcludedDeepPathLeavesItsAncestorsAdvertised(): void
    {
        self::assertEqualsCanonicalizing(
            ['author', 'comments'],
            $this->pathsFor('author-guarded-articles', IncAuthorGuardedArticle::class),
        );
    }

    #[Test]
    public function aSelfReferenceIsReEnteredAtMostTwice(): void
    {
        // The root counts as one appearance, so `cyclists` is descended into twice and
        // the third hop is advertised without being walked, well inside the cap of 5.
        self::assertSame(
            ['friends', 'friends.friends', 'friends.friends.friends'],
            $this->walk('cyclists', 5, IncSelfReferentialPerson::class),
        );
    }

    #[Test]
    public function theDepthCapStillBoundsASelfReference(): void
    {
        self::assertSame(['friends', 'friends.friends'], $this->walk('cyclists', 2, IncSelfReferentialPerson::class));
    }

    #[Test]
    public function aRelationBackToTheRootAdvertisesTheRootsOwnPathsThroughIt(): void
    {
        self::assertEqualsCanonicalizing(
            ['retryOf', 'retryOf.retryOf', 'retryOf.startedBy', 'startedBy'],
            $this->walk('runs', 2, IncRun::class, IncCompany::class),
        );
    }

    #[Test]
    public function aMutualLoopTerminatesWithoutADepthCap(): void
    {
        self::assertSame(
            ['b', 'b.a', 'b.a.b', 'b.a.b.a', 'b.a.b.a.b', 'b.a.b.a.b.a'],
            $this->walk('loop-as', null, IncLoopA::class, IncLoopB::class),
        );
    }

    /**
     * @param class-string<AbstractResource> $root
     *
     * @return list<string>
     */
    private function pathsFor(string $type, string $root): array
    {
        return $this->walk($type, 3, $root, IncPerson::class, IncCompany::class, IncComment::class);
    }

    /**
     * @param class-string<AbstractResource> ...$resources
     *
     * @return list<string>
     */
    private function walk(string $type, ?int $maxDepth, string ...$resources): array
    {
        $server = Server::make()->withMaxIncludeDepth($maxDepth);
        foreach ($resources as $resource) {
            $server = $server->register($resource);
        }

        return (new IncludePathResolver(new TypeMetadataResolver()))->pathsFor($server, $type);
    }
}

final class IncGuardedArticle extends AbstractResource
{
    public static string $type = 'guarded-articles';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('author', 'people'),
            BelongsTo::make('editor', 'people'),
            HasMany::make('comments', 'comments'),
        ];
    }

    public function getExcludedIncludePaths(): array
    {
        return ['editor'];
    }
}

final class IncAuthorGuardedArticle extends AbstractResource
{
    public static string $type = 'author-guarded-articles';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('author', 'people'),
            HasMany::make('comments', 'comments'),
        ];
    }

    public function getExcludedIncludePaths(): array
    {
        return ['author.company'];
    }
}

final class IncPerson extends AbstractResource
{
    public static string $type = 'people';

    public function fields(): array
    {
        return [Id::make(), BelongsTo::make('company', 'companies')];
    }
}

final class IncCompany extends AbstractResource
{
    public static string $type = 'companies';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }
}

final class IncComment extends AbstractResource
{
    public static string $type = 'comments';

    public function fields(): array
    {
        return [Id::make(), Str::make('body')];
    }
}

final class IncSelfReferentialPerson extends AbstractResource
{
    public static string $type = 'cyclists';

    public function fields(): array
    {
        return [Id::make(), HasMany::make('friends', 'cyclists')];
    }
}

final class IncRun extends AbstractResource
{
    public static string $type = 'runs';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('retryOf', 'runs'),
            BelongsTo::make('startedBy', 'companies'),
        ];
    }
}

final class IncLoopA extends AbstractResource
{
    public static string $type = 'loop-as';

    public function fields(): array
    {
        return [Id::make(), BelongsTo::make('b', 'loop-bs')];
    }
}

final class IncLoopB extends AbstractResource
{
    public static string $type = 'loop-bs';

    public function fields(): array
    {
        return [Id::make(), HasMany::make('a', 'loop-as')];
    }
}
