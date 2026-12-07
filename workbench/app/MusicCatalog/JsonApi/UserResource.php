<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\JsonApi;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Constraint\MinLength;
use haddowg\JsonApi\Resource\Constraint\Pattern;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Date;
use haddowg\JsonApi\Resource\Field\Email;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Ip;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Validation\Constraint\UniqueEntity;

/**
 * The `users` resource type (music-catalog domain) — the admin-only multi-server witness
 * (`server: 'admin'`, so `/users` 404s and `/admin/users` resolves) plus the validation
 * composition showcase: format subtypes ({@see Email}/{@see Ip}), a dynamic-key
 * {@see ArrayHash}, a genuine write-only `password`, and the composition trio on
 * `passwordConfirm` (an AtLeastOneOf, a conditional When, and an equality CompareField).
 * `email` carries a {@see UniqueEntity} rule (Laravel: `Rule::unique` pre-hydration).
 *
 * It is finally the catalogue's only cursor-only (keyset) collection: {@see pagination()}
 * pins a {@see CursorPaginator} for the primary `users` collection, so `GET /admin/users`
 * pages by opaque `page[after]`/`page[before]` cursor tokens rather than `page[number]`.
 * `tracks` offers cursor as one choice in its pagination menu; every other collection and
 * relation (including `users.playlists`, which resolves its paginator off the related
 * `playlists` resource) stays page-based.
 */
#[AsJsonApiResource(server: 'admin')]
final class UserResource extends AbstractResource
{
    public static string $type = 'users';

    public function fields(): array
    {
        return [
            Id::make()->example('1'),
            Email::make('email')->example('ada@example.com')->required()->strict()->constrain(new UniqueEntity(['email'])),
            Str::make('displayName')->example('Ada')->storedAs('display_name')->required(),
            Date::make('birthDate')->example('1990-12-10')->storedAs('birth_date')->nullable(),
            ArrayHash::make('preferences')->example(['theme' => 'dark'])->minProperties(0)->maxProperties(20)->sortKeys()->guaranteed(),
            Ip::make('lastSeenIp')->example('203.0.113.7')->storedAs('last_seen_ip')->nullable(),
            Str::make('password')->example('correct-horse-9')->writeOnly()->minLength(8)->requiredOnCreate(),
            Str::make('passwordConfirm')->example('correct-horse-9')
                ->computed()
                ->writeOnly()
                ->atLeastOneOf(
                    new MinLength(8),
                    new Pattern('^.*[0-9].*$'),
                )
                ->when(
                    static fn(mixed $value): bool => $value !== null && $value !== '',
                    static function (StrBuilder $field): void {
                        $field->minLength(8);
                    },
                )
                ->compareWith('password', Comparison::EqualTo),
            HasMany::make('playlists', 'playlists'),
            HasOne::make('library', 'libraries'),

            // Favorites live on the default server, which this server reads them from as a
            // remote type (workbench/config/remote/admin/favorites.json). A relation to a
            // remote type is read-only. `favorites` reads them by the owner's `user` filter, a
            // cursor page at a time, linking to further pages with the owner's own cursors.
            // `pinnedFavorite` reads the id the user row stores, and its linkage renders only
            // once the owner admits the id, since a private favorite's id would otherwise show
            // to anyone who reads the user.
            HasMany::make('favorites', 'favorites', 'user')->readOnly()->exampleId('1')
                ->paginate(CursorPaginator::make()),
            BelongsTo::make('pinnedFavorite', 'favorites')->readOnly()->withData()->admitsLinkage()->exampleId('1'),
        ];
    }

    /**
     * Pin the cursor (keyset) strategy for this resource's primary collection — the
     * catalogue's only cursor-only collection. Returning a {@see CursorPaginator} verbatim replaces
     * the server default (page-based) for `GET /admin/users` alone: the endpoint pages by
     * opaque `page[after]`/`page[before]` tokens (count-free, no total), and the OpenAPI
     * projector advertises exactly that cursor `page[…]` vocabulary for it. The keyset needs
     * a total order; with no requested `?sort` and no {@see defaultSort()}, the resolver
     * terminates the keyset on the `id` primary key alone, so the order is deterministic
     * without any extra config.
     */
    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return CursorPaginator::make();
    }

    /**
     * Include safeguard C: the dotted include paths a client may request with `users` as the
     * root — playlists, each playlist's owner, and the library, but NOT `playlists.tracks`.
     *
     * @return list<string>
     */
    public function getAllowedIncludePaths(): array
    {
        return ['playlists', 'playlists.owner', 'library', 'favorites', 'favorites.user', 'pinnedFavorite', 'pinnedFavorite.user'];
    }
}
