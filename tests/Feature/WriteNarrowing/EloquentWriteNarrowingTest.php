<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\WriteNarrowing;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see WriteNarrowingTestCase} over Eloquent.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentWriteNarrowingTest extends WriteNarrowingTestCase
{
    protected function store(): string
    {
        return 'eloquent';
    }
}
