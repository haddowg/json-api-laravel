<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\Tests\Fixtures\MemberMove\MemberMoveInMemoryServiceProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\Providers\ForeignKeyInMemoryServiceProvider;

/**
 * {@see ForeignKeyMemberMoveHookConformanceTestCase} on the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryForeignKeyMemberMoveHookConformanceTest extends ForeignKeyMemberMoveHookConformanceTestCase
{
    protected function conformanceServiceProviders(): array
    {
        return [ForeignKeyInMemoryServiceProvider::class, MemberMoveInMemoryServiceProvider::class];
    }
}
