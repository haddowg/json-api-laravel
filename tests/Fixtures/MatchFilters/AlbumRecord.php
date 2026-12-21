<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

/**
 * The in-memory twin of {@see Album}.
 */
final class AlbumRecord
{
    public ?TrackRecord $lead = null;

    /**
     * @param list<TrackRecord> $tracks
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?LabelRecord $label = null,
        public ?string $archived = null,
        public array $tracks = [],
    ) {}
}
