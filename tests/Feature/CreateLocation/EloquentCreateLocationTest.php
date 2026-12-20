<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\CreateLocation;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see CreateLocationTestCase} over Eloquent.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentCreateLocationTest extends CreateLocationTestCase
{
    protected function store(): string
    {
        return 'eloquent';
    }
}
