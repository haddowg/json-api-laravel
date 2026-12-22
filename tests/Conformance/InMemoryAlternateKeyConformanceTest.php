<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see AlternateKeyConformanceTestCase} against the in-memory witness, whose stores key
 * every row by its rendered id.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryAlternateKeyConformanceTest extends AlternateKeyConformanceTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
