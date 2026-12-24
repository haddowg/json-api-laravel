<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\FilterBuilderInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Filter\WhereThrough;
use haddowg\JsonApi\Resource\Filter\WhereThroughIn;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\AlbumResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\InverseCatalog;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\InverseRowsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\ListenerResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\PlaylistItem;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\PlaylistPolicy;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\PlaylistResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\TrackResource;
use haddowg\JsonApiLaravel\Tests\Support\InteractsWithOpenApiDocument;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A relation declared with `inverseOf()` that nothing can back, that the Eloquent provider can't
 * read, or that would show what its forward relation restricts fails route registration and
 * `jsonapi:optimize`.
 *
 * @internal
 */
final class InverseRowsGuardTest extends Orchestra
{
    use InteractsWithOpenApiDocument;

    /**
     * @var array<string, mixed>
     */
    private array $settings = [];

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.openapi.cache_path', \sys_get_temp_dir() . '/jsonapi-artifacts-' . \uniqid());
        foreach ($this->settings as $key => $value) {
            $config->set('inverse_rows.' . $key, $value);
        }

        return [JsonApiServiceProvider::class, InverseRowsServiceProvider::class];
    }

    protected function tearDown(): void
    {
        InverseCatalog::reset();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{\Closure(): void, string}>
     */
    public static function refusals(): iterable
    {
        $rows = static fn(): \haddowg\JsonApi\Resource\Field\MorphToManyBuilder => MorphToMany::make('items', ['tracks', 'episodes'])->through(PlaylistItem::class);

        yield 'a forward relation nothing declares' => [
            static fn() => self::tracks(BelongsToMany::make('playlists', 'playlists')->inverseOf('entries')),
            '"playlists" declares no relation of that name',
        ];
        yield 'a forward relation that is no link-row relation' => [
            static fn() => self::tracks(BelongsToMany::make('playlists', 'playlists')->inverseOf('curator')),
            'is not a MorphToMany declared with identifiedByRows()',
        ];
        yield 'a forward relation without this member type' => [
            static function (): void {
                InverseCatalog::$rows = MorphToMany::make('items', ['episodes'])->through(PlaylistItem::class)->identifiedByRows(owner: 'playlist', type: 'item_type', id: 'item_id');
            },
            'doesn\'t declare "tracks" as a member type',
        ];
        yield 'a forward relation with a read permission' => [
            static function (): void {
                InverseCatalog::$rows = InverseCatalog::bareItems()->security(read: 'view-items');
            },
            'has a read permission the inverse does not inherit',
        ];
        yield 'a hidden forward relation' => [
            static function (): void {
                InverseCatalog::$rows = InverseCatalog::bareItems()->hidden();
            },
            'which is hidden, so the inverse would show what that relation withholds',
        ];
        yield 'an owner that is an attribute' => [
            static function () use ($rows): void {
                InverseCatalog::$rows = $rows()->identifiedByRows(owner: 'playlist_id', type: 'item_type', id: 'item_id');
            },
            'which the Eloquent provider cannot read: "playlist_id", the owner field of its link rows, is not a belongsTo relation of ' . PlaylistItem::class,
        ];
        yield 'an owner reaching another model' => [
            static function () use ($rows): void {
                InverseCatalog::$rows = $rows()->identifiedByRows(owner: 'addedBy', type: 'item_type', id: 'item_id');
            },
            'addedBy() belongs to',
        ];
        yield 'rows that are no model' => [
            static function (): void {
                InverseCatalog::$rows = MorphToMany::make('items', ['tracks', 'episodes'])->through(\stdClass::class)->identifiedByRows(owner: 'playlist', type: 'item_type', id: 'item_id');
            },
            'which is not an Eloquent model',
        ];
    }

    /**
     * @param \Closure(): void $declare
     */
    #[Test]
    #[DataProvider('refusals')]
    public function aDeclarationNothingCanServeFailsAtBootAndOptimize(\Closure $declare, string $problem): void
    {
        $declare();

        self::assertStringContainsString($problem, $this->bootProblem());
        self::assertStringContainsString($problem, $this->optimizeProblems());
    }

    /**
     * @return iterable<string, array{FilterInterface|FilterBuilderInterface|SortInterface, string}>
     */
    public static function criteria(): iterable
    {
        yield 'a pivot column after it' => [Where::make('slot', 'position')->through('playlists.pivot'), '`pivot` follows "playlists", the inverse of the relation "items"'];
        yield 'a relation of the pivot row after it' => [Where::make('adder', 'name')->through('playlists.pivot.addedBy'), '`pivot` follows "playlists", the inverse of the relation "items"'];
        yield 'WhereThrough' => [WhereThrough::make('playlists.name'), 'which WhereThrough and WhereThroughIn can\'t cross'];
        yield 'WhereThroughIn' => [WhereThroughIn::make('names', 'playlists.name'), 'which WhereThrough and WhereThroughIn can\'t cross'];
        yield 'a sort' => [SortByField::make('byPlaylist', 'name')->through('playlists'), 'crosses a to-many relation'];
    }

    #[Test]
    #[DataProvider('criteria')]
    public function aFilterOrSortThatCantCrossAnInverseFails(FilterInterface|FilterBuilderInterface|SortInterface $criterion, string $problem): void
    {
        self::tracks(InverseCatalog::playlists());
        if ($criterion instanceof SortInterface) {
            InverseCatalog::$sorts['tracks'] = [$criterion];
        } else {
            InverseCatalog::$filters['tracks'] = [$criterion];
        }

        foreach (['eloquent', 'memory'] as $store) {
            $this->settings['store'] = $store;
            self::assertStringContainsString($problem, $this->optimizeProblems(), $store);
        }
    }

    #[Test]
    public function aDefaultOrderByAPivotFieldNeedsAProviderThatQueriesTheRows(): void
    {
        self::tracks(InverseCatalog::playlists()->defaultSort(new SortDirective(SortByField::make('position'), descending: true)));
        self::assertSame('', $this->optimizeProblems());

        $this->settings['store'] = 'memory';
        self::assertStringContainsString('Relation "playlists" on resource type "tracks" is ordered by the pivot field "position"', $this->optimizeProblems());
    }

    #[Test]
    public function aPolicyMethodOfTheOwnersCountsAsAReadPermission(): void
    {
        $this->settings['policy'] = PlaylistPolicy::class;
        $problem = 'has a read permission the inverse does not inherit';

        self::assertStringContainsString($problem, $this->bootProblem());
        self::assertStringContainsString($problem, $this->optimizeProblems());

        $resources = [PlaylistResource::class, TrackResource::class, AlbumResource::class, ListenerResource::class];
        foreach ([true, false, 'view-lists'] as $read) {
            $this->settings = ['policy' => PlaylistPolicy::class, 'resources' => $resources];
            self::tracks(InverseCatalog::playlists()->security(read: $read));
            InverseCatalog::$rows = MorphToMany::make('items', ['tracks'])->through(PlaylistItem::class)->identifiedByRows(owner: 'playlist', type: 'item_type', id: 'item_id');
            $this->refreshApplication();
            self::assertSame([], $this->resolve(ServableResourceWarmer::class)->warm());
        }
    }

    #[Test]
    public function anOwnerTypeMissingFromTheServerFails(): void
    {
        $this->settings['resources'] = [TrackResource::class, AlbumResource::class, ListenerResource::class];
        self::tracks(InverseCatalog::playlists());

        self::assertStringContainsString('"playlists" is not registered on this server', $this->bootProblem());
    }

    #[Test]
    public function anOwnerProviderOfTheApplicationsOwnLimitsTheDeclaration(): void
    {
        $this->settings['scoped'] = true;
        InverseCatalog::$fields['episodes'] = [Id::make()->uuid(), Str::make('title')];

        // The provider reads no pivot rows, so it can't render the forward relation's fields.
        self::tracks(InverseCatalog::playlists());
        self::assertStringContainsString('ScopedPlaylistProvider, the provider of its related type "playlists", reads no pivot rows', $this->optimizeProblems());

        InverseCatalog::$rows = InverseCatalog::bareItems();
        self::tracks(InverseCatalog::playlists());
        self::assertSame('', $this->optimizeProblems());

        // An EXISTS can't apply that provider's scope to the playlists it matches.
        InverseCatalog::$filters['tracks'] = [WhereHas::make('inPlaylist', 'playlists')];
        self::assertStringContainsString('inPlaylist', $this->optimizeProblems());
    }

    /**
     * Gives the tracks `$relation` as their only relation.
     */
    private static function tracks(\haddowg\JsonApi\Resource\Field\FieldInterface|\haddowg\JsonApi\Resource\Field\FieldBuilderInterface $relation): void
    {
        InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), $relation];
    }

    private function bootProblem(): string
    {
        try {
            $this->refreshApplication();
        } catch (\LogicException $e) {
            return $e->getMessage();
        }

        return '';
    }

    private function optimizeProblems(): string
    {
        $settings = $this->settings;
        $this->settings['routes'] = false;
        $this->refreshApplication();
        $this->settings = $settings;

        return \implode("\n", $this->resolve(ServableResourceWarmer::class)->warm());
    }
}
