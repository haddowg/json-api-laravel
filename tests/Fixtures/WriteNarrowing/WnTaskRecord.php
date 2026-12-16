<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteNarrowing;

/**
 * The in-memory witness's task.
 */
final class WnTaskRecord
{
    /**
     * @param list<string>          $tags
     * @param ?array<string, mixed> $window
     * @param ?array<string, mixed> $step
     * @param ?array<string, mixed> $contact
     * @param list<WnTaskRecord>    $watchers
     */
    public function __construct(
        public string $id = '',
        public WnState $state = WnState::Queued,
        public ?string $label = null,
        public ?int $priority = null,
        public ?int $ceiling = null,
        public string $note = '',
        public ?string $code = null,
        public ?string $reason = null,
        public ?string $slug = null,
        public array $tags = [],
        public ?array $window = null,
        public ?array $step = null,
        public ?array $contact = null,
        public ?WnTaskRecord $parent = null,
        public array $watchers = [],
    ) {}
}
