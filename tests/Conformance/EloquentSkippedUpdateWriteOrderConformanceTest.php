<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\Tests\Fixtures\WriteOrder\UpdateSkippingServiceProvider;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see EloquentWriteOrderConformanceTest} with the queues written by a persister whose
 * `update()` doesn't call the one it extends: the handler still writes what that persister
 * holds, so every case stores the same rows.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentSkippedUpdateWriteOrderConformanceTest extends EloquentWriteOrderConformanceTest
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), UpdateSkippingServiceProvider::class];
    }
}
