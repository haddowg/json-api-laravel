<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\WriteNarrowing;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see WriteNarrowingTestCase} over the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryWriteNarrowingTest extends WriteNarrowingTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
