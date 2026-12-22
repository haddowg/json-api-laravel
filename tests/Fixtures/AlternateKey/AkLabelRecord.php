<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkLabel}.
 */
final class AkLabelRecord
{
    public function __construct(
        public string $id = '',
        public string $name = '',
    ) {}
}
