<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\CreateLocation;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see CreateLocationTestCase} over the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryCreateLocationTest extends CreateLocationTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
