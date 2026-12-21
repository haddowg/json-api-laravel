<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see WhereMatchesConformanceTestCase} against the in-memory witness, core's reference
 * negation.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryWhereMatchesConformanceTest extends WhereMatchesConformanceTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
