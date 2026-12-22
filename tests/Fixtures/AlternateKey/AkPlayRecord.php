<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

/**
 * The in-memory twin of {@see AkPlay}.
 */
final class AkPlayRecord
{
    public function __construct(
        public string $id = '',
        public ?string $subject_type = null,
        public ?string $subject_id = null,
        public ?AkAlbumRecord $album = null,
    ) {}
}
