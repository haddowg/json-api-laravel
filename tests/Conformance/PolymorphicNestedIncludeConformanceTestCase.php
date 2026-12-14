<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A nested include below a polymorphic relation whose types only partly declare it: a post's
 * `feature` and `related` reach authors and tags, and only tags declare `owner`. The answer
 * depends on the types the relation could hold, never on the ones a page holds, so an author
 * renders without `owner` and a tag's owner is included. Asserted identically on the in-memory
 * witness and the reference Eloquent provider over the same blog graph.
 */
#[Group('spec:fetching-includes')]
abstract class PolymorphicNestedIncludeConformanceTestCase extends Orchestra
{
    public const string MEDIA_TYPE = 'application/vnd.api+json';

    #[Test]
    public function aMorphToPageMixingTypesRendersEachWithWhatItsTypeDeclares(): void
    {
        $response = $this->fetch('/api/posts?include=feature.owner');

        $response->assertOk();
        self::assertSame(['authors:1', 'tags:2'], self::keys($response->json('included')));
        $tag = self::includedOne($response, 'tags', '2');
        $owner = (array) ($tag['relationships']['owner'] ?? []);
        self::assertArrayHasKey('data', $owner);
        self::assertNull($owner['data'] ?? null);
        self::assertArrayNotHasKey('owner', self::includedOne($response, 'authors', '1')['relationships'] ?? []);
    }

    #[Test]
    public function aMorphToManyIncludesTheDeclaringMembersTargets(): void
    {
        $response = $this->fetch('/api/posts/1?include=related.owner');

        $response->assertOk();
        self::assertSame(['authors:1', 'tags:1'], self::keys($response->json('included')));
        self::assertSame(['type' => 'authors', 'id' => '1'], self::includedOne($response, 'tags', '1')['relationships']['owner']['data'] ?? null);
        self::assertArrayNotHasKey('owner', self::includedOne($response, 'authors', '1')['relationships'] ?? []);
    }

    #[Test]
    public function aCollectionMixingBothRelationsAnswersTheSame(): void
    {
        $response = $this->fetch('/api/posts?include=feature.owner,related.owner');

        $response->assertOk();
        self::assertSame(['authors:1', 'tags:1', 'tags:2'], self::keys($response->json('included')));
    }

    #[Test]
    public function aMixedRelatedPageRendersEachMemberWithWhatItsTypeDeclares(): void
    {
        $response = $this->fetch('/api/posts/1/related?include=owner');

        $response->assertOk();
        /** @var list<array{type: string, id: string, relationships?: array<string, array{data?: mixed}>}> $data */
        $data = $response->json('data');
        $byKey = [];
        foreach ($data as $member) {
            $byKey[$member['type'] . ':' . $member['id']] = $member;
        }
        self::assertSame(['type' => 'authors', 'id' => '1'], $byKey['tags:1']['relationships']['owner']['data'] ?? null);
        self::assertArrayNotHasKey('owner', $byKey['authors:1']['relationships'] ?? []);
        // The author is primary data, so it is never also included.
        self::assertSame([], self::keys($response->json('included')));
    }

    #[Test]
    public function aMixedRelatedResourceOfTheLackingTypeRendersWithoutIt(): void
    {
        $response = $this->fetch('/api/posts/2/feature?include=owner');

        $response->assertOk();
        $response->assertJsonPath('data.type', 'authors');
        self::assertArrayNotHasKey('owner', (array) ($response->json('data.relationships') ?? []));
        self::assertSame([], self::keys($response->json('included')));
    }

    #[Test]
    public function aNameNoTypeOfTheUnionDeclaresIsStillUnrecognized(): void
    {
        $response = $this->fetch('/api/posts?include=feature.bogus');

        $response->assertStatus(400);
        $response->assertJsonPath('errors.0.code', 'INCLUSION_UNRECOGNIZED');
        $response->assertJsonPath('errors.0.source.parameter', 'include');
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return array{relationships?: array<string, array{data?: mixed}>}
     */
    protected static function includedOne(TestResponse $response, string $type, string $id): array
    {
        /** @var list<array{type: string, id: string, relationships?: array<string, array{data?: mixed}>}> $included */
        $included = $response->json('included') ?? [];
        foreach ($included as $resource) {
            if ($resource['type'] === $type && $resource['id'] === $id) {
                return $resource;
            }
        }

        self::fail(\sprintf('%s:%s is not included.', $type, $id));
    }

    /**
     * @return list<string>
     */
    protected static function keys(mixed $resources): array
    {
        $keys = [];
        foreach (\is_array($resources) ? $resources : [] as $resource) {
            if (\is_array($resource) && \is_string($resource['type'] ?? null) && \is_string($resource['id'] ?? null)) {
                $keys[] = $resource['type'] . ':' . $resource['id'];
            }
        }
        \sort($keys);

        return $keys;
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function fetch(string $uri): TestResponse
    {
        return $this->get($uri, ['Accept' => self::MEDIA_TYPE]);
    }
}
