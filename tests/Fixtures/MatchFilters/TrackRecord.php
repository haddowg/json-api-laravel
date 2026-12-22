<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

/**
 * The in-memory twin of {@see Track}.
 */
final class TrackRecord
{
    public ?string $album_id;

    public ?string $previous_id;

    public ?string $original_id = null;

    public ?TrackRecord $original = null;

    public function __construct(
        public string $id,
        public string $title,
        public ?int $mix,
        public ?int $master,
        public ?AlbumRecord $album = null,
        public ?TrackRecord $previous = null,
    ) {
        $this->album_id = $album?->id;
        $this->previous_id = $previous?->id;
    }
}
