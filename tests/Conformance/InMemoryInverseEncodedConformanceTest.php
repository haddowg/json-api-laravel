<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see InverseEncodedConformanceTestCase} against the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryInverseEncodedConformanceTest extends InverseEncodedConformanceTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
