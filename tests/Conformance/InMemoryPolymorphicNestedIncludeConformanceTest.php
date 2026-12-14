<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\Relations\BlogRelationsServiceProvider;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class InMemoryPolymorphicNestedIncludeConformanceTest extends PolymorphicNestedIncludeConformanceTestCase
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, BlogRelationsServiceProvider::class];
    }
}
