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
use Workbench\App\LinkRows\Fixtures;
use Workbench\App\Models\Board;
use Workbench\App\Models\Note;
use Workbench\App\Models\Photo;

/**
 * An identified `MorphToMany` ordered by a sort that builds its own Eloquent expression, on a
 * board the Eloquent provider serves: its endpoints query the link rows, but the numbered first
 * page that renders with a board is sorted in memory, so rendering one is a `500`, and
 * `jsonapi:optimize` warns about it.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentLinkRowEloquentOnlyCriteriaTest extends Orchestra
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
        $config->set('link_row_criteria.store', 'eloquent');

        return [JsonApiServiceProvider::class, LinkRowCriteriaServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(\dirname(__DIR__, 2) . '/workbench/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (Fixtures::notes() as $id => $title) {
            Note::query()->create(['id' => $id, 'title' => $title]);
        }
        foreach (Fixtures::photos() as $id => $caption) {
            Photo::query()->create(['id' => $id, 'caption' => $caption]);
        }
        foreach (Fixtures::boards() as $id => $row) {
            $board = Board::query()->create(['id' => $id, 'name' => $row['name']]);
            foreach ($row['items'] as $item) {
                $board->boardItems()->create(['item_type' => $item['type'], 'item_id' => $item['id'], 'position' => $item['position'], 'label' => $item['label']]);
            }
        }
    }

    #[Test]
    #[Group('spec:fetching-sorting')]
    public function theEndpointsOrderTheLinkRowsButAnIncludedFirstPageIsA500(): void
    {
        foreach (['/api/boards/1/items', '/api/boards/1/relationships/items'] as $path) {
            $response = $this->get($path, ['Accept' => self::MEDIA_TYPE]);
            self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
            $members = [];
            foreach ((array) $response->json('data') as $member) {
                self::assertIsArray($member);
                $members[] = [$member['type'] ?? null, $member['id'] ?? null];
            }
            self::assertSame([['photos', '1'], ['photos', '2']], $members, $path);
        }

        $response = $this->get('/api/boards/1?include=items', ['Accept' => self::MEDIA_TYPE]);
        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('UNSUPPORTED_SORT', $response->json('errors.0.code'));
    }

    #[Test]
    public function optimizeWarnsThatTheRenderedFirstPageIsSortedInMemory(): void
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
            'The sort "position" (haddowg\JsonApiLaravel\Tests\Fixtures\EloquentOnlyCriteria\LinkRowPosition) of relation "items" on type "boards" runs only on the Eloquent provider, but the first page it renders with a parent is sorted in memory, so rendering one is a 500.',
        ], $logger->warnings);
    }
}
