<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\Providers\GateOrderInMemoryServiceProvider;

/**
 * {@see MemberMoveHookConformanceTestCase} on the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryMemberMoveHookConformanceTest extends MemberMoveHookConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return GateOrderInMemoryServiceProvider::class;
    }
}
