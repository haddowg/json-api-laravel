<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\Providers\ReadOnlyRelationshipsInMemoryServiceProvider;

/**
 * {@see ReadOnlyRelationshipRejectionConformanceTestCase} on the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryReadOnlyRelationshipRejectionConformanceTest extends ReadOnlyRelationshipRejectionConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return ReadOnlyRelationshipsInMemoryServiceProvider::class;
    }
}
