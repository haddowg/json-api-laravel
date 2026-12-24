<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see InverseRowsConformanceTestCase} against the in-memory witness, which queries no pivot
 * field.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryInverseRowsConformanceTest extends InverseRowsConformanceTestCase
{
    protected function store(): string
    {
        return 'memory';
    }

    #[Test]
    public function aPivotFilterOrSortIsRefused(): void
    {
        $this->read('/api/tracks/1/playlists?sort=position', 400);
        $this->read('/api/tracks/1/relationships/playlists?filter[note]=first', 400);
    }
}
