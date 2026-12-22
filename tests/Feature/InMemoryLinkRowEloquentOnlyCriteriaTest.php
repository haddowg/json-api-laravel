<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\EloquentOnlyCriteria\LinkRowCriteriaServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * An identified `MorphToMany` ordered by a sort that builds its own Eloquent expression, on a
 * board the in-memory provider serves: its link rows are sorted in memory whatever its member
 * types' providers, so every read of them is a `500`, and `jsonapi:optimize` warns about it.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryLinkRowEloquentOnlyCriteriaTest extends Orchestra
{
    private const string MEDIA_TYPE = 'application/vnd.api+json';

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('link_row_criteria.store', 'memory');

        return [JsonApiServiceProvider::class, LinkRowCriteriaServiceProvider::class];
    }

    #[Test]
    #[Group('spec:fetching-sorting')]
    public function readingTheLinkRowsIsA500(): void
    {
        foreach (['/api/boards/1?include=items', '/api/boards/1/items', '/api/boards/1/relationships/items'] as $path) {
            $response = $this->get($path, ['Accept' => self::MEDIA_TYPE]);
            self::assertSame(500, $response->getStatusCode(), $path . ': ' . $response->getContent());
            self::assertSame('UNSUPPORTED_SORT', $response->json('errors.0.code'), $path);
        }
    }

    #[Test]
    public function optimizeWarnsThatTheLinkRowsAreSortedInMemory(): void
    {
        $logger = new class extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $warnings = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $this->app?->instance(LoggerInterface::class, $logger);
        $this->app?->forgetInstance(ServableResourceWarmer::class);

        $warmer = $this->app?->make(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);
        $warmer->warm();

        self::assertSame([
            'The sort "position" (haddowg\JsonApiLaravel\Tests\Fixtures\EloquentOnlyCriteria\LinkRowPosition) of relation "items" on type "boards" runs only on the Eloquent provider, but its link rows are filtered and sorted in memory, so a request using it is a 500.',
        ], $logger->warnings);
    }
}
