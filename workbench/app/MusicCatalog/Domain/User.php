<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\Domain;

use haddowg\JsonApi\Remote\RemoteResourceObject;

/**
 * A user — a plain mutable domain object seeded into the in-memory provider. The backing
 * object for BOTH the admin-only `users` type and the curated `public-profiles` view.
 */
final class User
{
    /**
     * @param array<string, mixed>      $preferences the dynamic-key ArrayHash attribute
     * @param list<Playlist>            $playlists   the user's playlists
     * @param ?Library                  $library     the user's library
     * @param ?string                   $pinnedFavoriteId the id of the favorite the user pinned, which the admin server reads from the default server
     */
    public function __construct(
        public string $id = '',
        public string $email = '',
        public string $display_name = '',
        public ?\DateTimeImmutable $birth_date = null,
        public array $preferences = [],
        public ?string $last_seen_ip = null,
        public ?string $password = null,
        public bool $is_admin = false,
        public array $playlists = [],
        public ?Library $library = null,
        public ?string $pinnedFavoriteId = null,
    ) {}

    /**
     * The pinned favorite as the admin server's `pinnedFavorite` relation reads it: an
     * identifier the remote provider loads from the favorites' owner.
     */
    public function getPinnedFavorite(): ?RemoteResourceObject
    {
        return $this->pinnedFavoriteId === null ? null : RemoteResourceObject::identifier('favorites', $this->pinnedFavoriteId);
    }
}
