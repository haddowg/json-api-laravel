<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

/**
 * The in-memory twin of {@see Track}.
 */
final class TrackRecord
{
    public ?string $album_id;

    public function __construct(
        public string $id,
        public string $title,
        public ?int $mix,
        public ?int $master,
        public ?AlbumRecord $album = null,
    ) {
        $this->album_id = $album?->id;
    }
}
