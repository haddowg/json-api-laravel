<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\FetchOneSelfLink;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see FetchOneSelfLinkTestCase} over Eloquent.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentFetchOneSelfLinkTest extends FetchOneSelfLinkTestCase
{
    protected function store(): string
    {
        return 'eloquent';
    }
}
