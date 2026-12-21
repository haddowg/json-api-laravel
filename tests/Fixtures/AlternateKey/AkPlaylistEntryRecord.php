<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkPlaylistEntry}.
 */
final class AkPlaylistEntryRecord
{
    public function __construct(
        public string $entry_type = '',
        public string $entry_id = '',
    ) {}
}
