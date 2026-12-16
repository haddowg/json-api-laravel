<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\Providers\MemberMoveRuleInMemoryServiceProvider;

/**
 * {@see MemberMoveRuleConformanceTestCase} on the in-memory witness.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryMemberMoveRuleConformanceTest extends MemberMoveRuleConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return MemberMoveRuleInMemoryServiceProvider::class;
    }
}
