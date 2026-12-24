<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded\EncodedCatalog;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded\InverseEncodedServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A filter crossing an inverse relation of a type with an id encoder, whose link rows hold keys,
 * wire ids or both, over the {@see EncodedCatalog}.
 */
abstract class InverseEncodedConformanceTestCase extends Orchestra
{
    /**
     * `eloquent` or `memory`.
     */
    abstract protected function store(): string;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('inverse_encoded.store', $this->store());
        $config->set('jsonapi.base_uri', 'http://localhost/api');
        $config->set('jsonapi.openapi.cache_path', \sys_get_temp_dir() . '/jsonapi-artifacts-' . \uniqid());
        $config->set('app.debug', true);

        return [JsonApiServiceProvider::class, InverseEncodedServiceProvider::class];
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function filters(): iterable
    {
        yield 'linked by neither form' => ['clips?filter[unmixed]=1', ['clip-4', 'clip-5', 'clip-6', 'clip-7']];
        yield 'by the key and by the wire id' => ['clips?filter[mixtapeName]=Dawn', ['clip-1', 'clip-2']];
        yield 'by both forms at once, and under another stored type' => ['clips?filter[mixtapeName]=Dusk', ['clip-3', 'clip-8']];
        yield 'a hidden owner' => ['clips?filter[mixtapeName]=Secret', []];
        yield 'an owner no filter value names' => ['clips?filter[mixtapeName]=Nothing', []];
        yield 'two inverses in a row' => ['clips?filter[shelfName]=Open', ['clip-1', 'clip-2', 'clip-3', 'clip-8']];
        yield 'a hidden second owner' => ['clips?filter[shelfName]=Closed', []];
        yield 'a hidden first owner' => ['clips?filter[shelfName]=Far', []];
        yield 'the second one existing' => ['clips?filter[shelved]=1', ['clip-1', 'clip-2', 'clip-3', 'clip-8']];
        yield 'both the filter and its complement' => ['clips?filter[mixed]=1&filter[unmixed]=1', []];
        yield 'in the middle of a path' => ['reels?filter[mixed]=1', ['1', '2', '4', '5']];
        yield 'in the middle of a path, by name' => ['reels?filter[mixtapeName]=Dusk', ['2', '4']];
        yield 'two in the middle of a path' => ['reels?filter[shelfName]=Open', ['1', '2', '4']];
        yield 'two in the middle of a path, the first owner hidden' => ['reels?filter[shelfName]=Far', []];
        yield 'an encoded owner that is a member itself' => ['mixtapes?filter[shelved]=1', ['mixtape-1', 'mixtape-2']];
        yield 'an encoded owner that is a member of nothing visible' => ['mixtapes?filter[loose]=1', ['mixtape-4']];
        yield 'a plain id' => ['tunes?filter[mixed]=1', ['1']];
        yield 'a plain id linked by nothing visible' => ['tunes?filter[unmixed]=1', ['2', '3']];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('filters')]
    public function aFilterMatchesEveryFormOfAnId(string $path, array $expected): void
    {
        self::assertSame($expected, $this->page($path)[0]);
    }

    #[Test]
    public function aFilterAndItsComplementSplitEveryMember(): void
    {
        [$first, $mixed] = $this->page('clips?filter[mixed]=1');
        self::assertSame(['clip-1', 'clip-2', 'clip-3', 'clip-8', 'clip-101', 'clip-102', 'clip-103', 'clip-104', 'clip-105', 'clip-106'], $first);
        self::assertSame(4 + EncodedCatalog::BULK, $mixed);
        self::assertSame(4, $this->page('clips?filter[unmixed]=1')[1]);
        self::assertSame(8 + EncodedCatalog::BULK, $this->page('clips')[1]);
        self::assertSame(EncodedCatalog::BULK, $this->page('clips?filter[mixtapeName]=Bulk')[1]);
        // Bulk is on no visible shelf, so its clips are the ones on a loose mixtape.
        self::assertSame(EncodedCatalog::BULK, $this->page('clips?filter[onLooseMixtape]=1')[1]);
    }

    #[Test]
    public function aFilterAgreesWithTheRelationItCrosses(): void
    {
        foreach (['clip-1' => ['mixtape-1'], 'clip-2' => ['mixtape-1'], 'clip-3' => ['mixtape-2'], 'clip-4' => [], 'clip-5' => [], 'clip-6' => [], 'clip-7' => [], 'clip-8' => ['mixtape-2'], 'clip-101' => ['mixtape-4']] as $clip => $mixtapes) {
            self::assertSame($mixtapes, $this->page('clips/' . $clip . '/mixtapes')[0], $clip);
        }
    }

    /**
     * @return array{list<string>, mixed} the ids at `$path` and the total it counts
     */
    protected function page(string $path): array
    {
        $response = $this->get('/api/' . $path, ['Accept' => 'application/vnd.api+json']);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . \json_encode($response->json('errors.0.detail')));
        $data = $response->json('data');
        self::assertIsArray($data);
        /** @var list<string> $ids */
        $ids = \array_column($data, 'id');

        return [$ids, $response->json('meta.total')];
    }
}
