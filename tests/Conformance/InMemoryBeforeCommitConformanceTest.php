<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\Providers\BcInMemoryServiceProvider;

/**
 * {@see BeforeCommitConformanceTestCase} on the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryBeforeCommitConformanceTest extends BeforeCommitConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return BcInMemoryServiceProvider::class;
    }
}
