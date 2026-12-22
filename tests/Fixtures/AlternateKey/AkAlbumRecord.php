<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkAlbum}.
 */
final class AkAlbumRecord
{
    public function __construct(
        public string $identifier = '',
        public string $title = '',
        public ?AkArtistRecord $artist = null,
        public ?AkLabelRecord $label = null,
        /** @var list<AkArtistRecord> */
        public array $features = [],
    ) {}
}
