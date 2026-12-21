<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkReview}.
 */
final class AkReviewRecord
{
    public function __construct(
        public string $id = '',
        public string $body = '',
        public ?string $artist_id = null,
    ) {}
}
