<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\JsonApi;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\BelongsToBuilder;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Boolean;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Slug;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\Uuid;
use haddowg\JsonApi\Resource\Filter\DateRange;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\ResourceLifecycleHooksInterface;
use haddowg\JsonApiLaravel\Hook\ResourceLifecycleHooksTrait;
use haddowg\JsonApiLaravel\Operation\Operation;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Workbench\App\MusicCatalog\Domain\Playlist as PlaylistDomain;
use Workbench\App\MusicCatalog\Security\PlaylistApiPolicy;

/**
 * The `playlists` resource type (music-catalog domain) — the kitchen-sink witness:
 *  - an app-minted **UUID** id (`uuid()->generated()`);
 *  - a read-only `slug` DERIVED from `title` by the {@see beforeCreate()} AND
 *    {@see beforeUpdate()} hooks (the Laravel hook seam standing in for the Symfony
 *    example's hydrator override, which the `AsJsonApiResource` attribute does not yet
 *    carry; deriving on both writes keeps a retitled playlist's slug fresh);
 *  - **per-type lifecycle hooks**: {@see beforeCreate()} stamps an
 *    `externalId` + slug; {@see beforeDelete()} guards against deleting a non-empty playlist
 *    (a `409`);
 *  - **API-distinct ability names** — `update` → `curate` (an owner gate) and
 *    `delete` → `deletePlaylist` (admin-only), Gate-resolved to the {@see PlaylistApiPolicy}
 *    methods registered in the wiring provider's `boot()`. Only the mutating operations
 *    declare an ability, so — like the Symfony example's `securityUpdate`/`securityDelete`
 *    expressions — the OpenAPI projection secures PATCH/DELETE explicitly while create and
 *    the reads inherit the document-level default requirement (the byte-compat contract; a
 *    type-wide `policy:` attribute would instead project every operation as secured — that
 *    dedicated-policy-class idiom is showcased by the `Security` suite);
 *  - **per-relation security** on `owner` (`security(read: 'inspectOwner')`) beside the
 *    curated `publicOwner` (one-entity-two-types), the plain `belongsToMany` `tracks`, and
 *    the pivot-bearing `belongsToMany` `orderedTracks` (position/weight/addedAt via the
 *    `mc_playlist_track` association — the count-free pivot witness).
 *
 * The type is served on both servers because {@see TrackResource} is (a track's `playlists`
 * relation exposes `GET /tracks/{id}/playlists`, which returns playlist resource objects)
 * and because a user's `playlists` relation does the same under `/admin`. This class serves
 * the default server, where `owner` is read-only, and {@see PlaylistAdminResource} extends
 * it to serve the admin server, where `owner` stays writable. Each server reads only its
 * own class's attribute, so the admin class repeats this one.
 */
#[AsJsonApiResource(
    server: ['default'],
    // Only update + delete declare an ability — create and the reads carry no ability, so
    // (with no type-wide policy) they inherit the document-level default requirement, exactly
    // as the Symfony example's playlist (which declares only securityUpdate/securityDelete).
    abilities: [
        Operation::Update->value => 'curate',
        Operation::Delete->value => 'deletePlaylist',
    ],
    tags: ['Library'],
    // Deleting a playlist needs the admin scope on top of the write scope the resolver gives.
    operationScopes: ['delete' => ['library:write', 'library:admin']],
)]
class PlaylistResource extends AbstractResource implements ResourceLifecycleHooksInterface
{
    use ResourceLifecycleHooksTrait;

    public static string $type = 'playlists';

    public function fields(): array
    {
        return [
            Id::make()->example('0b9e3c34-2f4e-4c1a-9a57-6d3b2a1f8c10')->uuid()->generated()->build(),
            Str::make('title')->example('Road trip')->required()->guaranteed(),
            Slug::make('slug')->readOnly()->guaranteed(),
            Boolean::make('public')->example(true)->default(false)->guaranteed()->build(),
            Uuid::make('externalId')->example('5f1d7c2e-8a4b-4e6f-9c3d-2b1a0e9f8d7c')->storedAs('external_id')->nullable(),
            // `owner` targets the admin-only `users` type — the full record — and is
            // therefore linkage-only: withoutRelatedEndpoint() drops
            // `GET /playlists/{id}/owner` and its `related` link, because `users` is not
            // registered on the default server and an endpoint returning a `users`
            // resource object cannot be served there. A linkage `{type: users, id}`
            // asserts no shape; an admin client dereferences it at `/admin/users/{id}`.
            // exampleId() gives its linkage examples an id where `users` is not registered.
            // A default-server client has no user id to write either, so owner() declares
            // it read-only here and PlaylistAdminResource keeps it writable under `/admin`.
            $this->owner(),
            // The renamed-relation witness: served at `/playlists/{id}/public-owner` and
            // `/playlists/{id}/relationships/public-owner`, and its links and the OpenAPI
            // paths name that segment. The member name and `?include=publicOwner` keep the
            // relation name, and the old `publicOwner` segment is still answered.
            BelongsTo::make('publicOwner', 'public-profiles')->storedAs('owner')->withUriFieldName('public-owner'),
            BelongsToMany::make('tracks', 'tracks')
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->countable(),
            // The pivot witness: the same `tracks` type via the `mc_playlist_track`
            // association (position/weight/added_at). Declaring fields() renders + validates
            // + upserts the join columns; `position` is required-on-create, `weight` is a
            // second writable field constrained `weight >= position`, `addedAt` is
            // server-owned (readOnly). Deliberately NOT countable — the count-free pivot
            // witness (its related endpoint paginates two-per-page, a ?withCount is a 400).
            BelongsToMany::make('orderedTracks', 'tracks')
                ->fields(
                    Integer::make('position')->example(1)->required()->guaranteed()->min(1)->build(),
                    Integer::make('weight')->example(2)->compareWith('position', Comparison::GreaterThanOrEqual)->build(),
                    DateTime::make('addedAt')->example('2024-06-01T09:30:00+00:00')->storedAs('added_at')->readOnly()->guaranteed()->build(),
                )
                // `->integer()` types the documented value: `pivot.` is an Eloquent
                // convention this package resolves, so core cannot read a type off the
                // backing pivot field the way it would off a plain column.
                //
                // `filter[addedAt]` reaches the same pivot row through `->through('pivot')`,
                // the pivot row of the relation the filter runs under, so the range reads the
                // `addedAt` pivot field as declared: an RFC 3339 range, typed in the document
                // from the field, on the related and relationship endpoints and in
                // `relatedQuery[orderedTracks][filter]`.
                ->withFilters(
                    Where::make('position', 'pivot.position')->integer(),
                    Where::make('weight', 'pivot.weight')->integer(),
                    DateRange::make('addedAt', 'addedAt')->through('pivot')->describedAs('When the track was added to the playlist.'),
                )
                ->extractUsing(static function (mixed $playlist): array {
                    if (!$playlist instanceof PlaylistDomain) {
                        return [];
                    }

                    $tracks = [];
                    foreach ($playlist->entries as $entry) {
                        if ($entry->track !== null) {
                            $tracks[] = $entry->track;
                        }
                    }

                    return $tracks;
                })
                ->paginate(PagePaginator::make()->withDefaultPerPage(2)),
        ];
    }

    /**
     * The `owner` relation as the default server serves it: read-only, since `users` is
     * admin-only and a client of this server cannot name a user.
     */
    protected function owner(): BelongsToBuilder
    {
        return BelongsTo::make('owner', 'users')
            ->security(read: 'inspectOwner')
            ->withoutRelatedEndpoint()
            ->exampleId('1')
            ->readOnly();
    }

    /**
     * A mutating before-create hook: derive the read-only `slug` from `title` and stamp an
     * `externalId` when the create omitted one. A before hook runs before the persister
     * flush, so the values are durably persisted.
     */
    public function beforeCreate(object $entity, HookContext $context): void
    {
        $this->deriveSlug($entity);

        $externalId = Accessor::get($entity, 'external_id');
        if (!\is_string($externalId) || $externalId === '') {
            $id = Accessor::get($entity, 'id');
            Accessor::set($entity, 'external_id', 'ext-' . (\is_scalar($id) ? (string) $id : ''));
        }
    }

    /**
     * A mutating before-update hook: re-derive the read-only `slug` from `title` on every
     * write, so a PATCH that retitles a playlist updates its slug too. The Symfony example's
     * playlist hydrator runs its title→slug fan-out on create AND update; deriving only on
     * create would leave a retitled playlist with a stale slug (a wire-observable divergence).
     */
    public function beforeUpdate(object $entity, object $original, HookContext $context): void
    {
        $this->deriveSlug($entity);
    }

    /**
     * A before-delete guard: refuse to delete a playlist that still references tracks,
     * aborting with a `409` the route-scoped renderer emits. An empty playlist deletes
     * normally.
     */
    public function beforeDelete(object $entity, HookContext $context): void
    {
        $tracks = Accessor::get($entity, 'tracks');
        $count = \is_countable($tracks) ? \count($tracks) : 0;
        if ($count > 0) {
            throw new ConflictHttpException('Cannot delete a playlist that still has tracks.');
        }
    }

    /**
     * Derive the read-only `slug` from the entity's current `title` — the shared title→slug
     * fan-out {@see beforeCreate()} and {@see beforeUpdate()} both run.
     */
    private function deriveSlug(object $entity): void
    {
        $title = Accessor::get($entity, 'title');
        $slug = \is_string($title) ? \trim((string) \preg_replace('/[^a-z0-9]+/', '-', \strtolower($title)), '-') : '';
        Accessor::set($entity, 'slug', $slug);
    }
}
