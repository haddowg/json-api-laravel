<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationWriteDescription;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresSelfLink;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\OpenApi\Metadata\MetadataSource;
use haddowg\JsonApiLaravel\Tests\Fixtures\WriteDescription\ShelfResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\WriteDescription\WriteDescriptionServiceProvider;
use haddowg\JsonApiLaravel\Tests\Support\InteractsWithOpenApiDocument;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The relation metadata reports a relation's `describedAsOnWrite()` text and the type
 * metadata its serializer's `emitsSelfLink()`, so the document describes a relation where
 * it is written and gives a type that opts out of its `self` link no `self`.
 *
 * @internal
 */
#[Group('openapi')]
final class OpenApiWriteDescriptionAndSelfLinkTest extends Orchestra
{
    use InteractsWithOpenApiDocument;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, WriteDescriptionServiceProvider::class];
    }

    #[Test]
    public function theRelationMetadataReportsTheWriteDescription(): void
    {
        self::assertSame(ShelfResource::VOLUMES, $this->relation('volumes')->description());
        self::assertSame(ShelfResource::VOLUMES_ON_WRITE, $this->relation('volumes')->writeDescription());
    }

    #[Test]
    public function aRelationDescribedOnceReportsNoWriteDescription(): void
    {
        self::assertSame(ShelfResource::FEATURED, $this->relation('featured')->description());
        self::assertNull($this->relation('featured')->writeDescription());
    }

    #[Test]
    public function theTypeMetadataReportsTheSerializersSelfLinkOptOut(): void
    {
        self::assertTrue($this->type('shelves')->emitsSelfLink());
        self::assertFalse($this->type('volumes')->emitsSelfLink());
        self::assertFalse($this->type('shelfmarks')->emitsSelfLink());
    }

    #[Test]
    public function aCreateAndAnUpdateDescribeTheRelationForAWriter(): void
    {
        foreach (['ShelvesCreateRequest', 'ShelvesUpdateRequest'] as $request) {
            $relationships = $this->arrayAt($this->document(), 'components', 'schemas', $request, 'properties', 'data', 'properties', 'relationships', 'properties');

            self::assertSame([
                '$ref' => '#/components/schemas/ShelvesVolumesRelationship',
                'description' => ShelfResource::VOLUMES_ON_WRITE,
            ], $relationships['volumes'] ?? null, $request);
            self::assertSame([
                '$ref' => '#/components/schemas/ShelvesFeaturedRelationship',
                'description' => ShelfResource::FEATURED,
            ], $relationships['featured'] ?? null, $request);
        }
    }

    #[Test]
    public function aRelationshipWriteKeepsItsGeneratedSentenceAndAddsTheWriteDescription(): void
    {
        $operations = $this->arrayAt($this->document(), 'paths', '/shelves/{id}/relationships/volumes');

        self::assertSame(
            'Adds the supplied members to the `volumes` relationship of a shelf. ' . ShelfResource::VOLUMES_ON_WRITE,
            $this->at($operations, 'post', 'description'),
        );
        self::assertSame(
            'Removes the supplied members from the `volumes` relationship of a shelf. ' . ShelfResource::VOLUMES_ON_WRITE,
            $this->at($operations, 'delete', 'description'),
        );
        self::assertSame(
            'Fully replaces the `volumes` relationship of a shelf with the supplied linkage. ' . ShelfResource::VOLUMES_ON_WRITE,
            $this->at($operations, 'patch', 'description'),
        );
    }

    #[Test]
    public function theReadsKeepTheReadDescription(): void
    {
        $document = $this->document();

        self::assertSame(ShelfResource::VOLUMES, $this->at($document, 'paths', '/shelves/{id}/relationships/volumes', 'get', 'description'));
        self::assertSame(ShelfResource::VOLUMES, $this->at($document, 'paths', '/shelves/{id}/volumes', 'get', 'description'));
        self::assertSame(
            ['$ref' => '#/components/schemas/ShelvesVolumesRelationship'],
            $this->at($document, 'components', 'schemas', 'ShelvesResource', 'properties', 'relationships', 'properties', 'volumes'),
        );
        self::assertStringStartsWith(ShelfResource::VOLUMES . ' ', $this->describes($document, 'ShelvesVolumesRelationship'));
    }

    #[Test]
    public function aTypeThatOptsOutGetsLinksOfItsOwnWithNoSelf(): void
    {
        $document = $this->document();

        foreach (['volumes' => 'Volumes', 'shelfmarks' => 'Shelfmarks'] as $type => $name) {
            self::assertSame([
                'type' => 'object',
                'description' => \sprintf('The `links` of a resource object of type `%s`. Its resource objects carry no `self` link.', $type),
                'additionalProperties' => ['$ref' => '#/components/schemas/LinkObject'],
            ], $this->at($document, 'components', 'schemas', $name . 'ResourceLinks'));
            self::assertSame(
                ['$ref' => \sprintf('#/components/schemas/%sResourceLinks', $name)],
                $this->at($document, 'components', 'schemas', $name . 'Resource', 'properties', 'links'),
            );
        }

        self::assertSame(
            ['$ref' => '#/components/schemas/ResourceLinks'],
            $this->at($document, 'components', 'schemas', 'ShelvesResource', 'properties', 'links'),
        );
        self::assertSame(\max(GeneratorContract::BASELINE, GeneratorContract::SELF_LINK_OPT_OUT), $this->at($document, 'info', 'x-generator', 'contract'));
    }

    #[Test]
    public function theExamplesShowAnOptedOutResourceWithoutASelfLink(): void
    {
        $document = $this->document();

        $created = $this->arrayAt($document, 'paths', '/volumes', 'post', 'responses', '201', 'content', 'application/vnd.api+json', 'example', 'data');
        self::assertSame('volumes', $created['type'] ?? null);
        self::assertArrayNotHasKey('links', $created);

        $related = $this->arrayAt($document, 'paths', '/shelves/{id}/volumes', 'get', 'responses', '200', 'content', 'application/vnd.api+json', 'example', 'data', 0);
        self::assertSame('volumes', $related['type'] ?? null);
        self::assertArrayNotHasKey('links', $related);

        self::assertSame(
            ['href' => '/api/shelves/s1'],
            $this->at($document, 'paths', '/shelves/{id}', 'get', 'responses', '200', 'content', 'application/vnd.api+json', 'example', 'data', 'links', 'self'),
        );
    }

    #[Test]
    public function theServedResourcesMatchTheDocument(): void
    {
        self::assertNull($this->getJson('/api/volumes/v1', ['Accept' => 'application/vnd.api+json'])->assertOk()->json('data.links'));
        self::assertNull($this->getJson('/api/shelfmarks/v1', ['Accept' => 'application/vnd.api+json'])->assertOk()->json('data.links'));
        self::assertSame(
            'http://localhost/api/shelves/s1',
            $this->getJson('/api/shelves/s1', ['Accept' => 'application/vnd.api+json'])->assertOk()->json('data.links.self.href'),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function document(): array
    {
        return $this->resolve(DocumentFactory::class)->forServer('default')->toArray();
    }

    /**
     * @param array<array-key, mixed> $document
     */
    private function describes(array $document, string $schema): string
    {
        $description = $this->at($document, 'components', 'schemas', $schema, 'description');
        self::assertIsString($description);

        return $description;
    }

    private function type(string $name): DeclaresSelfLink
    {
        foreach ($this->resolve(MetadataSource::class)->forServer('default')->types() as $type) {
            if ($type->type() === $name) {
                self::assertInstanceOf(DeclaresSelfLink::class, $type);

                return $type;
            }
        }

        self::fail(\sprintf('No %s type.', $name));
    }

    private function relation(string $name): DeclaresRelationWriteDescription
    {
        $relations = \array_filter(
            $this->shelves()->relations(),
            static fn(RelationMetadataInterface $relation): bool => $relation->name() === $name,
        );
        $relation = \array_values($relations)[0] ?? null;
        self::assertInstanceOf(DeclaresRelationWriteDescription::class, $relation);

        return $relation;
    }

    private function shelves(): TypeMetadataInterface
    {
        return $this->type('shelves');
    }
}
