<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see InverseKeysConformanceTestCase} against the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryInverseKeysConformanceTest extends InverseKeysConformanceTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
