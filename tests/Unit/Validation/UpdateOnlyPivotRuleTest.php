<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\Validation;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\IntegerBuilder;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApiLaravel\Validation\ConstraintTranslator;
use haddowg\JsonApiLaravel\Validation\JsonPointerBuilder;
use haddowg\JsonApiLaravel\Validation\ResourceValidator;
use haddowg\JsonApiLaravel\Validation\ValidationFailed;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * A pivot field's rule declared for updates judges what a member sends for a row it
 * already has, and leaves alone the stored value of a pivot member it left out. Track `t1`
 * is in the playlist with a rank and a weight outside those rules.
 *
 * @internal
 */
#[CoversClass(ResourceValidator::class)]
final class UpdateOnlyPivotRuleTest extends Orchestra
{
    private const array STORED = ['t1' => ['position' => 4, 'rank' => 9, 'weight' => 2]];

    #[Test]
    public function aStoredPivotValueTheMemberLeftOutIsNotJudged(): void
    {
        self::assertSame([], $this->violations(['label' => 1], 'tracks'));
        self::assertSame([], $this->violations(['label' => 1], null));
    }

    #[Test]
    public function aSentPivotValueIsJudged(): void
    {
        self::assertSame(['/data/relationships/tracks/data/0/meta/pivot/rank'], $this->violations(['rank' => 9], 'tracks'));
        self::assertSame(['/data/0/meta/pivot/rank'], $this->violations(['rank' => 9], null));
    }

    #[Test]
    public function aComparisonRunsWhenEitherSideIsSent(): void
    {
        // weight >= position, with a stored weight of 2.
        self::assertSame(['/data/relationships/tracks/data/0/meta/pivot/weight'], $this->violations(['position' => 3], 'tracks'));
        self::assertSame(['/data/0/meta/pivot/weight'], $this->violations(['weight' => 3], null));
        self::assertSame([], $this->violations(['weight' => 4], 'tracks'));
    }

    #[Test]
    public function aNewMemberIsOutsideTheUpdateRules(): void
    {
        self::assertSame([], $this->violations(['rank' => 9, 'position' => 4, 'weight' => 2], 'tracks', 't2'));
    }

    /**
     * Each violation's pointer.
     *
     * @param array<string, mixed> $pivot
     *
     * @return list<?string>
     */
    private function violations(array $pivot, ?string $embedded, string $id = 't1'): array
    {
        $relation = (new UpdateOnlyPivotRuleResource())->relationNamed('tracks');
        self::assertNotNull($relation);

        $app = $this->app;
        \assert($app !== null);
        /** @var ValidationFactory $factory */
        $factory = $app->make(ValidationFactory::class);
        $validator = new ResourceValidator($factory, new ConstraintTranslator(), new JsonPointerBuilder());

        try {
            $validator->validateRelationshipLinkage(
                $relation,
                new ToManyRelationship([new ResourceIdentifier('tracks', $id, meta: ['pivot' => $pivot])]),
                existingPivot: self::STORED,
                request: new JsonApiRequest((new Psr17Factory())->createServerRequest('PATCH', '/playlists/7')),
                embeddedRelationName: $embedded,
            );
        } catch (ValidationFailed $exception) {
            return \array_map(static fn($error): ?string => $error->source?->pointer, $exception->getErrors());
        }

        return [];
    }
}

final class UpdateOnlyPivotRuleResource extends AbstractResource
{
    public static string $type = 'playlists';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsToMany::make('tracks', 'tracks')->fields(
                Integer::make('position'),
                Integer::make('label')->nullable(),
                Integer::make('rank')->onUpdate(static fn(IntegerBuilder $field) => $field->max(5)),
                Integer::make('weight')->onUpdate(static fn(IntegerBuilder $field) => $field->compareWith('position', Comparison::GreaterThanOrEqual)),
            ),
        ];
    }
}
