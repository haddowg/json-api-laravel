<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkArtist}.
 */
final class AkArtistRecord
{
    public function __construct(
        public string $identifier = '',
        public string $name = '',
        /** @var list<AkAlbumRecord> */
        public array $albums = [],
    ) {}
}
