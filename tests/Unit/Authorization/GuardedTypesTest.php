<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\Authorization;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApiLaravel\Authorization\Authorizer;
use haddowg\JsonApiLaravel\Authorization\GuardedTypes;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiLaravel\DataProvider\AbstractDataProvider;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use Illuminate\Auth\Access\Gate;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(GuardedTypes::class)]
final class GuardedTypesTest extends TestCase
{
    #[Test]
    public function a_type_remote_on_one_server_and_local_on_another_is_scoped_only_where_it_is_remote(): void
    {
        // The remote provider claims `favorites` only for the server the request runs on.
        $remote = new class extends AbstractDataProvider {
            public string $server = 'default';

            public function supports(string $type): bool
            {
                return $type === 'favorites' && $this->server === 'admin';
            }

            public function fetchOne(string $type, string $id): ?object
            {
                return null;
            }

            public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
            {
                return new CollectionResult([]);
            }
        };
        $guarded = new GuardedTypes(
            new DataProviderRegistry([$remote, new InMemoryDataProvider('favorites', [])]),
            new DataPersisterRegistry([]),
            new Authorizer(new Gate(new Container(), static fn(): null => null), []),
        );

        self::assertFalse($guarded->isScoped('default', 'favorites'));

        $remote->server = 'admin';
        self::assertTrue($guarded->isScoped('admin', 'favorites'));

        $remote->server = 'default';
        self::assertFalse($guarded->isScoped('default', 'favorites'), 'each server keeps its own answer');
    }
}
