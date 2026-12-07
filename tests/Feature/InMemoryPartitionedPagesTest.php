<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\Partition\PartitionedArticleResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\Partition\PartitionServiceProvider;
use haddowg\JsonApiLaravel\Tests\Support\InteractsWithOpenApiDocument;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A partitioned page served by the in-memory provider, counted per partition, with the cap
 * set through `jsonapi.pagination.max_partitions`, and the build check on the keys a
 * collection partitions by.
 *
 * @internal
 */
#[Group('spec:fetching-pagination')]
final class InMemoryPartitionedPagesTest extends Orchestra
{
    use InteractsWithOpenApiDocument;

    public const string MEDIA_TYPE = 'application/vnd.api+json';

    protected function setUp(): void
    {
        PartitionedArticleResource::$key = 'category';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        PartitionedArticleResource::$key = 'category';
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, PartitionServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.base_uri', 'https://example.test');
        $config->set('jsonapi.servers.default.prefix', '');
        $config->set('jsonapi.pagination.max_partitions', 3);
    }

    #[Test]
    public function eachCategoryGetsACountedFirstPage(): void
    {
        $response = $this->get('/articles?filter[category]=guides,news,events&page[partition]=category&sort=title', ['Accept' => self::MEDIA_TYPE]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['3', '2', '4'], \array_column((array) $response->json('data'), 'id'));

        $meta = (array) $response->json('meta');
        self::assertSame([
            'guides' => ['ids' => ['3'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 1, 'total' => 1, 'lastPage' => 1]],
            'news' => ['ids' => ['2', '4'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 2, 'total' => 3, 'lastPage' => 2]],
            'events' => ['ids' => [], 'page' => ['currentPage' => 1, 'perPage' => 2, 'from' => 1, 'to' => 0, 'total' => 0, 'lastPage' => 0]],
        ], $meta['partitions'] ?? null);
        self::assertArrayNotHasKey('total', $meta);
    }

    #[Test]
    public function theConfiguredCapRefusesMoreValues(): void
    {
        $response = $this->get('/articles?filter[category]=guides,news,events,reviews&page[partition]=category', ['Accept' => self::MEDIA_TYPE]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('PAGE_PARTITION_LIMIT_EXCEEDED', $response->json('errors.0.code'));
    }

    #[Test]
    public function aListFilterKeyPassesTheBuildCheck(): void
    {
        self::assertSame([], $this->partitionProblems());
    }

    #[Test]
    public function aKeyWhoseFilterTakesNoListFailsTheBuildCheck(): void
    {
        PartitionedArticleResource::$key = 'title';

        self::assertCount(1, $problems = $this->partitionProblems());
        self::assertStringContainsString('"articles" partitions its pages by "title", but that filter does not take a comma-separated list', $problems[0]);
        $this->jsonApiArtisan('jsonapi:optimize')->assertExitCode(1);
    }

    #[Test]
    public function aKeyNamingNoFilterFailsTheBuildCheck(): void
    {
        PartitionedArticleResource::$key = 'author';

        self::assertCount(1, $problems = $this->partitionProblems());
        self::assertStringContainsString('"articles" partitions its pages by "author", but declares no filter with that key', $problems[0]);
    }

    /**
     * @return list<string>
     */
    private function partitionProblems(): array
    {
        return \array_values(\array_filter(
            $this->resolve(ServableResourceWarmer::class)->warm(),
            static fn(string $problem): bool => \str_contains($problem, 'partitions its pages'),
        ));
    }
}
