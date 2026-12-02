<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\RenderedLinkage;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\RenderedLinkage\RenderedLinkageServiceProvider;
use haddowg\JsonApiLaravel\Tests\Support\RenderedLinkageAssertions;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\User;

/**
 * Eager to-many linkage against the OpenAPI document's `required: ["data"]`: `shelves` hold
 * `books`, which a guest may not list, `staffBooks`, which a defined `viewStaffBooks` ability
 * refuses a guest, and `openBooks` and `curatedBooks`, which declare a public read. Only the
 * public two are required, and they carry `data` for every caller, while a guest gets the
 * others as links alone.
 *
 * @internal
 */
abstract class RenderedLinkageTestCase extends Orchestra
{
    use RenderedLinkageAssertions;

    public const string MEDIA_TYPE = 'application/vnd.api+json';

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
        $config->set('rendered_linkage.store', $this->store());
        $config->set('jsonapi.servers.default.prefix', '');

        return [JsonApiServiceProvider::class, RenderedLinkageServiceProvider::class];
    }

    #[Test]
    public function onlyTheRelationNoCallerCanBeRefusedRequiresData(): void
    {
        self::assertSame(['shelves' => ['openBooks', 'curatedBooks']], $this->requiredLinkage());
    }

    #[Test]
    public function everyRelationshipTheDocumentRequiresDataOfCarriesItForEveryCaller(): void
    {
        $required = $this->requiredLinkage();

        foreach (['guest' => null, 'reader' => $this->reader()] as $caller => $user) {
            if ($user !== null) {
                $this->actingAs($user);
            }
            foreach (['/shelves', '/shelves/1', '/shelves/1?include=openBooks', '/shelves?include=books'] as $path) {
                $response = $this->get($path, ['Accept' => self::MEDIA_TYPE]);
                self::assertSame(200, $response->getStatusCode(), $caller . ' ' . $path . ': ' . $response->getContent());
                $this->assertRequiredLinkageRenders($required, $response->json(), $caller . ' ' . $path);
            }
        }
    }

    #[Test]
    public function aRefusedCallerKeepsOnlyTheLinksOfAnEagerToManyTheDocumentDoesNotRequire(): void
    {
        $guest = $this->get('/shelves/1', ['Accept' => self::MEDIA_TYPE]);
        $guest->assertOk();
        self::assertArrayNotHasKey('data', (array) $guest->json('data.relationships.books'));
        self::assertNotNull($guest->json('data.relationships.books.links'));
        self::assertSame([['type' => 'books', 'id' => '1'], ['type' => 'books', 'id' => '2']], $guest->json('data.relationships.openBooks.data'));
        // A defined `view{Relation}` ability can refuse a caller, so the document requires nothing of it.
        self::assertArrayNotHasKey('data', (array) $guest->json('data.relationships.staffBooks'));

        $this->actingAs($this->reader());
        $reader = $this->get('/shelves/1', ['Accept' => self::MEDIA_TYPE]);
        self::assertSame([['type' => 'books', 'id' => '1'], ['type' => 'books', 'id' => '2']], $reader->json('data.relationships.books.data'));
    }

    private function reader(): User
    {
        return new User(['id' => 2, 'name' => 'Reader', 'can_write' => false, 'can_read' => true, 'is_admin' => false]);
    }
}
