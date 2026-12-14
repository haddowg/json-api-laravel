<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\Providers\LinkRowsInMemoryServiceProvider;

/**
 * {@see HookedLinkRowsConformanceTestCase} against the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryHookedLinkRowsConformanceTest extends HookedLinkRowsConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return LinkRowsInMemoryServiceProvider::class;
    }
}
