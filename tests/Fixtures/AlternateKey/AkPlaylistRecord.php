<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkPlaylist}.
 */
final class AkPlaylistRecord
{
    public function __construct(
        public string $id = '',
        public string $name = '',
        /** @var list<AkPlaylistEntryRecord> */
        public array $entries = [],
    ) {}
}
