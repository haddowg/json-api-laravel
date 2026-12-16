<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\LoadState;

use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentRelationshipLoadState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 */
#[CoversClass(EloquentRelationshipLoadState::class)]
final class EloquentDefaultLoadStateTest extends DefaultLoadStateTestCase
{
    #[Test]
    public function theEloquentLoadStateIsBoundByDefault(): void
    {
        self::assertInstanceOf(EloquentRelationshipLoadState::class, $this->app?->make(RelationshipLoadStateInterface::class));
    }

    #[Test]
    public function aToManyNothingAsksForRendersLinksOnly(): void
    {
        foreach (['/api/tpAlbums', '/api/tpAlbums/1'] as $uri) {
            $this->assertLinksOnly($uri, 'tracks');
        }
        // A pivot relation is no different.
        foreach (['/api/tpTracks', '/api/tpTracks/1'] as $uri) {
            $this->assertLinksOnly($uri, 'playlists');
            $this->assertLinksOnly($uri, 'cursorPlaylists');
        }
    }

    #[Test]
    public function aToManyNothingAsksForReadsNoRow(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->relationships('/api/tpTracks?fields[tpTracks]=title,playlists,cursorPlaylists', 'playlists');
        $queries = \array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        self::assertSame([], \array_values(\array_filter($queries, static fn(string $sql): bool => \str_contains($sql, 'tp_playlists') || \str_contains($sql, 'tp_entries'))), \implode("\n", $queries));
    }

    #[Test]
    public function anIncludeRendersTheLinkageAndAPivotRelationsPivot(): void
    {
        $this->assertRendersData('/api/tpAlbums/1?include=tracks', 'tracks');

        foreach ($this->relationships('/api/tpTracks/1?include=playlists', 'playlists') as $relationship) {
            $members = $relationship['data'] ?? null;
            self::assertIsArray($members);
            self::assertNotSame([], $members);
            foreach ($members as $member) {
                self::assertIsArray(\data_get($member, 'meta.pivot'));
            }
        }
    }

    #[Test]
    public function anOwnerSideToOneRendersItsIdentifier(): void
    {
        $this->assertRendersData('/api/tpTracks', 'album');
    }
}
