<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\LoadState;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentRelationshipLoadState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * A parent that is not an Eloquent model holds its relations in memory, so the default
 * load state reports them loaded and they render as they do with none bound.
 *
 * @internal
 */
#[CoversClass(EloquentRelationshipLoadState::class)]
final class InMemoryDefaultLoadStateTest extends DefaultLoadStateTestCase
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('through_pivot.store', 'memory');

        return parent::getPackageProviders($app);
    }

    #[Test]
    public function everyRelationOfAPlainObjectRendersItsLinkage(): void
    {
        foreach (['/api/tpAlbums', '/api/tpAlbums/1'] as $uri) {
            $this->assertRendersData($uri, 'tracks');
        }
        foreach (['/api/tpTracks', '/api/tpTracks/1'] as $uri) {
            $this->assertRendersData($uri, 'playlists');
        }
    }
}
