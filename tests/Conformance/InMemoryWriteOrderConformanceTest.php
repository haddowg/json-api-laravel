<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\Providers\PositionedInMemoryServiceProvider;

/**
 * {@see WriteOrderConformanceTestCase} against the in-memory witness, which holds the models
 * themselves: the check sees the rows written, and there is no separate copy to read as stored.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryWriteOrderConformanceTest extends WriteOrderConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return PositionedInMemoryServiceProvider::class;
    }

    protected function stored(): ?array
    {
        return null;
    }

    protected function assertStoredAsBefore(array $expected, mixed $actual): void
    {
        self::assertNull($actual);
    }
}
