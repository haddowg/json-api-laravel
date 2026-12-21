<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see WhereMatchesConformanceTestCase} against the in-memory witness, core's reference
 * negation.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryWhereMatchesConformanceTest extends WhereMatchesConformanceTestCase
{
    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aToggleOverAnEloquentQueryFragmentIsA500(): void
    {
        $response = $this->get('/api/mfTracks?filter[mixedLate]=true', ['Accept' => self::MEDIA_TYPE]);

        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('UNSUPPORTED_FILTER', $response->json('errors.0.code'));
    }

    protected function store(): string
    {
        return 'memory';
    }
}
