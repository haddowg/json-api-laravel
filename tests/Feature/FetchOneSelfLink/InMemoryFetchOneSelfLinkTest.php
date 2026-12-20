<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\FetchOneSelfLink;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see FetchOneSelfLinkTestCase} over the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryFetchOneSelfLinkTest extends FetchOneSelfLinkTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
