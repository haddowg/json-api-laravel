<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\Authorization\Authorizer;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables\AbilityCallablesServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables\GadgetRecord;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\User;

/**
 * A Gate ability registered as `[Class::class, 'method']` or `'Class@method'` is read from that
 * method, so a `view` check whose method takes the row is left to the type's scope and only one
 * that takes the user alone refuses a filter through it, at runtime and in the document.
 *
 * @internal
 */
#[CoversClass(Authorizer::class)]
final class ClassMethodGateAbilityTest extends Orchestra
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, AbilityCallablesServiceProvider::class];
    }

    #[Test]
    public function anArrayAbilityWhoseMethodTakesTheRowReadsTheRow(): void
    {
        self::assertFalse($this->authorizer()->decidesWithoutRow('owned-gadgets', 'viewOwnedGadget', new GadgetRecord()));
        self::assertSame(['1'], $this->boxIds('owned-boxes'));
        self::assertNotContains('ACCESS_DENIED', $this->documentedCodes('owned-boxes'));
    }

    #[Test]
    public function anArrayAbilityWhoseMethodTakesTheUserAloneDecidesWithoutTheRow(): void
    {
        self::assertTrue($this->authorizer()->decidesWithoutRow('guarded-gadgets', 'viewGuardedGadget', new GadgetRecord()));
        $this->filter('guarded-boxes')->assertForbidden()->assertJsonPath('errors.0.code', 'ACCESS_DENIED');
        self::assertSame(['1'], $this->boxIds('guarded-boxes', admin: true));
        self::assertContains('ACCESS_DENIED', $this->documentedCodes('guarded-boxes'));
    }

    #[Test]
    public function aClassAtMethodAbilityIsReadFromItsMethod(): void
    {
        self::assertFalse($this->authorizer()->decidesWithoutRow('named-gadgets', 'viewNamedGadget', new GadgetRecord()));
        self::assertSame(['1'], $this->boxIds('named-boxes'));
        self::assertNotContains('ACCESS_DENIED', $this->documentedCodes('named-boxes'));
    }

    private function authorizer(): Authorizer
    {
        $authorizer = $this->app?->make(Authorizer::class);
        self::assertInstanceOf(Authorizer::class, $authorizer);

        return $authorizer;
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function filter(string $type, bool $admin = false): TestResponse
    {
        $this->actingAs(new User(['id' => 1, 'name' => 'ada', 'is_admin' => $admin]));

        return $this->call('GET', '/api/' . $type . '?filter[gadgetCode]=g1', [], [], [], ['HTTP_ACCEPT' => 'application/vnd.api+json']);
    }

    /**
     * @return list<string>
     */
    private function boxIds(string $type, bool $admin = false): array
    {
        $data = $this->filter($type, $admin)->assertOk()->json('data');
        self::assertIsArray($data);

        return \array_values(\array_map(static fn(mixed $box): string => \is_array($box) && \is_string($box['id'] ?? null) ? $box['id'] : '', $data));
    }

    /**
     * The error codes the document's `GET /{type}` offers on a `403`.
     *
     * @return list<string>
     */
    private function documentedCodes(string $type): array
    {
        $factory = $this->app?->make(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $doc = $factory->forServer('default')->toArray();
        $examples = \data_get($doc, ['paths', '/' . $type, 'get', 'responses', '403', 'content', 'application/vnd.api+json', 'examples'], []);
        self::assertIsArray($examples);

        return \array_map('strval', \array_keys($examples));
    }
}
