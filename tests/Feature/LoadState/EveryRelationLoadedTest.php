<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\LoadState;

use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApiLaravel\Serializer\EveryRelationLoaded;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * An application's own binding wins over the default, and the one that reports every
 * relation loaded renders every to-many's linkage on every read.
 *
 * @internal
 */
#[CoversClass(EveryRelationLoaded::class)]
final class EveryRelationLoadedTest extends DefaultLoadStateTestCase
{
    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->singleton(RelationshipLoadStateInterface::class, EveryRelationLoaded::class);
    }

    #[Test]
    public function everyToManyOfAnEloquentModelRendersItsLinkage(): void
    {
        self::assertInstanceOf(EveryRelationLoaded::class, $this->app?->make(RelationshipLoadStateInterface::class));

        foreach (['/api/tpAlbums', '/api/tpAlbums/1'] as $uri) {
            $this->assertRendersData($uri, 'tracks');
        }
        foreach (['/api/tpTracks', '/api/tpTracks/1'] as $uri) {
            $this->assertRendersData($uri, 'playlists');
            $this->assertRendersData($uri, 'cursorPlaylists');
        }
    }
}
