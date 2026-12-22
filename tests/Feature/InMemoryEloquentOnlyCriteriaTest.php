<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\EloquentOnlyCriteria\EloquentOnlyCriteriaInMemoryServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * A sort that builds its own Eloquent expression, or a filter that applies its own Eloquent
 * query fragment, declared on a type the in-memory provider serves: a request using one is a
 * `500`, and `jsonapi:optimize` logs a warning naming it, since a custom provider may apply it
 * itself.
 *
 * @internal
 */
final class InMemoryEloquentOnlyCriteriaTest extends Orchestra
{
    private const string MEDIA_TYPE = 'application/vnd.api+json';

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, EloquentOnlyCriteriaInMemoryServiceProvider::class];
    }

    #[Test]
    #[Group('spec:fetching-sorting')]
    public function aRequestOrderingByAnEloquentExpressionIsA500(): void
    {
        foreach (['/api/scoreTeams?sort=topScore', '/api/scoreDivisions/1/pointedTeams?sort=points&page[number]=1'] as $path) {
            $response = $this->get($path, ['Accept' => self::MEDIA_TYPE]);
            self::assertSame(500, $response->getStatusCode(), $path . ': ' . $response->getContent());
            self::assertSame('UNSUPPORTED_SORT', $response->json('errors.0.code'), $path);
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aRequestUsingAnEloquentQueryFragmentIsA500(): void
    {
        $response = $this->get('/api/scoreTeams?filter[alpha]=1', ['Accept' => self::MEDIA_TYPE]);
        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('UNSUPPORTED_FILTER', $response->json('errors.0.code'));
    }

    #[Test]
    public function optimizeWarnsAboutEachEloquentOnlyFilterAndSort(): void
    {
        $logger = new class extends AbstractLogger {
            /**
             * @var list<array{string, string}>
             */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [\is_string($level) ? $level : '', (string) $message];
            }
        };
        $this->app?->instance(LoggerInterface::class, $logger);
        $this->app?->forgetInstance(ServableResourceWarmer::class);

        $warmer = $this->app?->make(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);
        $warmer->warm();

        $warnings = \array_values(\array_map(static fn(array $record): string => $record[1], \array_filter($logger->records, static fn(array $record): bool => $record[0] === 'warning')));
        $joined = \implode("\n", $warnings);

        self::assertStringContainsString('The sort "topScore" (Workbench\App\QueryOrderedSorts\QueryTeamSort) of type "scoreTeams" runs only on the Eloquent provider, but type "scoreTeams" is served by haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider', $joined);
        self::assertStringContainsString('The filter "alpha" (Workbench\App\QueryOrderedSorts\NamedAlpha) of type "scoreTeams"', $joined);
        self::assertStringContainsString('The sort "points" (Workbench\App\QueryOrderedSorts\QueryTeamSort) of relation "pointedTeams" on type "scoreDivisions" runs only on the Eloquent provider, but type "scoreTeams"', $joined);
    }
}
