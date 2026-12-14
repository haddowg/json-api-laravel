<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\JsonApi;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\Url;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;
use Workbench\App\MusicCatalog\Domain\Artist as ArtistDomain;
use Workbench\App\MusicCatalog\Models\Artist as ArtistModel;
use Workbench\App\MusicCatalog\Query\FullTextSearch;

/**
 * The `artists` resource type (music-catalog domain). Store-provided
 * auto-increment id; a computed read-only `trackCount`; a create-vs-update read-only
 * `createdAt`; and the `albums` HasMany back-reference.
 *
 * It is registered on both servers because {@see AlbumResource} is, and an album's
 * `artist` relation exposes `GET /albums/{id}/artist` — a related endpoint returns the
 * related type as primary data, so `artists` has to exist on every server that serves
 * albums.
 *
 * `abilities: ['read' => false, 'list' => false]` declares both reads fully public — the
 * byte-compat twin of the Symfony example's `securityRead:false`/`securityList:false`
 * (the OpenAPI projection emits `security: []` on each read).
 */
#[AsJsonApiResource(
    server: ['default', 'admin'],
    abilities: [
        Operation::FetchOne->value => false,
        Operation::FetchCollection->value => false,
    ],
)]
final class ArtistResource extends AbstractResource
{
    public static string $type = 'artists';

    public function fields(): array
    {
        return [
            Id::make()->example('1'),
            Str::make('name')->example('The Beatles')->required()->guaranteed()->maxLength(120)->sortable(),
            // Optional on create (the model derives it from `name`), but never empty: an
            // empty slug would break the singular `filter[slug]` lookup.
            Str::make('slug')->example('the-beatles')->minLength(1)->sortable()->guaranteed(),
            Url::make('website')->example('https://www.thebeatles.com')->nullable(),
            Str::make('bio')->example('Rock band formed in Liverpool in 1960.')->nullable()->maxLength(1000),
            Integer::make('trackCount')->example(17)
                ->computed()
                ->readOnly()
                ->extractUsing(static function (mixed $model): int {
                    $value = \is_object($model) ? Accessor::get($model, 'track_count') : null;

                    return \is_numeric($value) ? (int) $value : 0;
                }),
            DateTime::make('createdAt')->example('2024-03-01T12:00:00+00:00')->storedAs('created_at')->readOnlyOnUpdate()->sortable(),
            HasMany::make('albums', 'albums'),
        ];
    }

    public function filters(): array
    {
        return [
            Where::make('slug')->singular(),
            FullTextSearch::make('q', ['name', 'bio']),
            // Keeps artists with an album whose title contains the value, ignoring case,
            // on both providers. The bundle builds the same parameter from its Doctrine-only
            // WhereHasMatching.
            WhereThrough::make('albumTitle', 'albums.title')
                ->operator('like')
                ->describedAs('Only artists with an album whose title contains the value, ignoring case.')
                ->example('computer'),
        ];
    }

    /**
     * Object-aware so this resource can serve as a polymorphic member of `favorites`
     * (favoritable) and `libraries` (items): only a real Artist (model or POPO) is an
     * `artists` type.
     */
    public function getType(mixed $object): string
    {
        return $object instanceof ArtistModel || $object instanceof ArtistDomain ? 'artists' : '';
    }
}
