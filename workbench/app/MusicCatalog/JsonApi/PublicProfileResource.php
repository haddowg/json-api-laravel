<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\JsonApi;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;
use Workbench\App\MusicCatalog\Domain\User as UserDomain;
use Workbench\App\MusicCatalog\Models\User as UserModel;

/**
 * The `public-profiles` resource type (music-catalog domain) — the one-entity-two-types
 * witness: a curated, read-only, default-server view of the SAME User row the admin-only
 * `users` type exposes. Only `displayName` is declared, so no sparse fieldset, include, or
 * relationship can resurface the private columns; the curation is the field inventory.
 *
 * It is registered on both servers. The default surface is where it earns its keep — it is
 * the only User view a default-server client can reach. It joins the `admin` server
 * because {@see PlaylistResource} does, and a playlist's `publicOwner` relation exposes
 * `GET /playlists/{id}/public-owner`, which returns a `public-profiles` resource object
 * wherever playlists are served.
 */
#[AsJsonApiResource(
    server: ['default', 'admin'],
    operations: [Operation::FetchCollection, Operation::FetchOne],
    // A user can hide their profile; then no one reads it, directly or through a relation.
    abilities: [Operation::FetchOne->value => 'viewProfile'],
    tags: ['Library'],
)]
final class PublicProfileResource extends AbstractResource
{
    public static string $type = 'public-profiles';

    public function fields(): array
    {
        return [
            Id::make()->example('1'),
            Str::make('displayName')->example('Ada')->storedAs('display_name')->sortable()->guaranteed(),
            // The user's favorites, read by the favorites' `user` key. The default server
            // owns favorites; the admin server reads them from it as a remote type, so a
            // path such as `favorites.user.favorites` crosses back to the owner.
            HasMany::make('favorites', 'favorites', 'user')->readOnly()->exampleId('1'),
        ];
    }

    /**
     * Object-aware so this resource can be a relation target resolved by class: a real
     * User (model or POPO) is a `public-profiles` here.
     */
    public function getType(mixed $object): string
    {
        return $object instanceof UserModel || $object instanceof UserDomain ? 'public-profiles' : '';
    }
}
