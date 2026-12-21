<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkVenue}.
 */
final class AkVenueRecord
{
    public function __construct(
        public string $code = '',
        public string $name = '',
    ) {}
}
