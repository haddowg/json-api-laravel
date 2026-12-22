<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkPin}.
 */
final class AkPinRecord
{
    public function __construct(
        public string $id = '',
        public ?string $item_type = null,
        public ?string $item_id = null,
    ) {}
}
