<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\ComputedRelations;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * @internal
 */
#[CoversNothing]
final class InMemoryComputedRelationsTest extends ComputedRelationsTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
