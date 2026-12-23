<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\ForeignKeyAction\ForeignKeyActionServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * A collection action's filters cross a relation read through a foreign key as the collection's
 * own do, on the in-memory provider, whose rows don't hold the relation.
 *
 * @internal
 */
final class ForeignKeyActionFilterTest extends Orchestra
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.openapi.cache_path', \sys_get_temp_dir() . '/jsonapi-artifacts-' . \uniqid());

        return [JsonApiServiceProvider::class, ForeignKeyActionServiceProvider::class];
    }

    #[Test]
    public function anActionsFiltersMatchTheRowsTheCollectionsDo(): void
    {
        $headers = ['Accept' => 'application/vnd.api+json'];
        foreach (['filter[staffed]=1' => ['1'], 'filter[memberName]=Ada' => ['1'], 'filter[memberName]=Bix' => []] as $query => $ids) {
            $collection = $this->get('/api/fk-teams?' . $query, $headers)->assertOk()->json('data');
            self::assertSame($ids, \array_column((array) $collection, 'id'), $query);
            self::assertSame($ids, $this->post('/api/fk-teams/-actions/tally?' . $query, [], $headers + ['Content-Type' => 'application/vnd.api+json'])->assertOk()->json('meta.ids'), $query);
        }
    }
}
