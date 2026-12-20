<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\CreateLocation;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Testing\InteractsWithJsonApi;
use haddowg\JsonApiLaravel\Tests\Fixtures\CreateLocation\CreateLocationServiceProvider;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * A create's `201` names the created resource in `Location` only when the type serves its
 * fetch-one, so the header never points at a URL nothing answers. Runs on Eloquent
 * ({@see EloquentCreateLocationTest}) and the in-memory witness
 * ({@see InMemoryCreateLocationTest}).
 */
abstract class CreateLocationTestCase extends Orchestra
{
    use InteractsWithJsonApi;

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
        $config->set('create_location.store', $this->store());

        return [JsonApiServiceProvider::class, CreateLocationServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->store() === 'eloquent') {
            CreateLocationServiceProvider::migrate();
        }
    }

    #[Test]
    public function aTypeServingItsFetchOneSendsTheLocation(): void
    {
        $response = $this->create('clNotes');

        $id = $response->json('data.id');
        self::assertIsString($id);
        self::assertNotSame('', $id);
        $response->assertHeader('Location', 'http://localhost/api/clNotes/' . $id);
        self::assertSame('http://localhost/api/clNotes/' . $id, $response->json('data.links.self.href'));
        $this->jsonApi()->get('/api/clNotes/' . $id)->assertOk();
    }

    #[Test]
    public function aCreateOnlyTypeSendsNoLocation(): void
    {
        $response = $this->create('clReceipts');

        $response->assertHeaderMissing('Location');
        $id = $response->json('data.id');
        self::assertIsString($id);
        // The resource object still carries the convention self link.
        self::assertSame('http://localhost/api/clReceipts/' . $id, $response->json('data.links.self.href'));
        $this->jsonApi()->get('/api/clReceipts/' . $id)->assertNotFound();
    }

    #[Test]
    public function aTypeWithoutASelfLinkThatServesItsFetchOneSendsTheLocation(): void
    {
        $response = $this->create('clTokens');

        $id = $response->json('data.id');
        self::assertIsString($id);
        self::assertNull($response->json('data.links'));
        $response->assertHeader('Location', 'http://localhost/api/clTokens/' . $id);
        $this->jsonApi()->get('/api/clTokens/' . $id)->assertOk();
    }

    #[Test]
    public function aCreateOnlyStandalonePairSendsNoLocation(): void
    {
        $this->create('clPings')->assertHeaderMissing('Location');
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function create(string $type): TestResponse
    {
        return $this->jsonApi()
            ->withResource($type, attributes: ['body' => 'hello'])
            ->post('/api/' . $type)
            ->assertCreated();
    }
}
