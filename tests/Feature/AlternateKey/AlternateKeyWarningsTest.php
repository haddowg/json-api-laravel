<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\AlternateKey;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkCoded;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkCodedResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkComputedResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkLabelPinResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkPin;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkSlugged;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkSluggedResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AlternateKeyServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * `jsonapi:optimize` warns about how a type an Eloquent model serves looks its rows up by
 * id, and stays quiet about the alternate-key types the conformance tests serve.
 *
 * @internal
 */
#[CoversClass(ServableResourceWarmer::class)]
final class AlternateKeyWarningsTest extends Orchestra
{
    #[Test]
    public function aComputedIdWithNoEncoderIsWarnedAbout(): void
    {
        self::assertCount(1, $this->warningsContaining('"ak-computed" is computed or rendered by serializeUsing() and has no encoder'));
    }

    #[Test]
    public function aRouteKeyTheIdDoesntReadIsWarnedAbout(): void
    {
        $warnings = $this->warningsContaining('names "slug" as its route key');
        self::assertCount(2, $warnings, 'once for each type the model serves');
        self::assertStringContainsString("Declare Id::make('slug')", $warnings[0]);
    }

    #[Test]
    public function storingAlternateKeysOfTypesWithNoneIsWarnedAbout(): void
    {
        self::assertSame(
            ['Relation "item" of type "ak-label-pins" declares storesAlternateKeys(), but none of its types (ak-labels) reads its id from an alternate key, so its pairs hold primary keys either way.'],
            $this->warningsContaining('storesAlternateKeys()'),
        );
    }

    #[Test]
    public function anIdReadingAColumnTheTableLacksIsWarnedAbout(): void
    {
        self::assertSame(
            ['The id of type "ak-coded" is read from "id", which is not a column of ' . AkCoded::class . '\'s table "ak_coded", so no row can be looked up by it. Declare Id::make(\'code\') when the id is the primary key, or point the Id at the column that holds it.'],
            $this->warningsContaining('"ak-coded" is read from'),
        );
    }

    #[Test]
    public function alternateKeyTypesAreNotWarnedAbout(): void
    {
        self::assertSame([], $this->warningsContaining('"ak-artists"', '"ak-albums"', '"ak-venues"', '"ak-pins"', '"ak-plays"'));
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, AlternateKeyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        JsonApi::register([AkSluggedResource::class, AkComputedResource::class, AkLabelPinResource::class, AkCodedResource::class]);
        JsonApi::provider(new EloquentDataProvider([
            'ak-coded' => AkCoded::class,
            'ak-slugged' => AkSlugged::class,
            'ak-computed' => AkSlugged::class,
            'ak-label-pins' => AkPin::class,
        ]), priority: -64);
    }

    protected function defineDatabaseMigrations(): void
    {
        AlternateKeyServiceProvider::migrate();
        Schema::create('ak_coded', static function (Blueprint $table): void {
            $table->string('code')->primary();
        });
    }

    /**
     * The warnings a warm-up logs that contain any of `$needles`.
     *
     * @return list<string>
     */
    private function warningsContaining(string ...$needles): array
    {
        $logger = new class extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $warnings = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ($level === 'warning') {
                    $this->warnings[] = (string) $message;
                }
            }
        };
        $this->app?->instance(LoggerInterface::class, $logger);
        $warmer = $this->app?->make(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);
        $warmer->warm();

        return \array_values(\array_filter($logger->warnings, static function (string $warning) use ($needles): bool {
            foreach ($needles as $needle) {
                if (\str_contains($warning, $needle)) {
                    return true;
                }
            }

            return false;
        }));
    }
}
