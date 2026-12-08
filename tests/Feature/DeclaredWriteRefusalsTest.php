<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\Tests\Fixtures\WriteRefusals\WriteRefusalsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Support\InteractsWithOpenApiDocument;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A persister of the application's own decides which relationship write refusals the
 * document offers when it implements `DeclaresWriteRefusalsInterface`, and offers every one
 * when it doesn't.
 *
 * @internal
 */
#[CoversNothing]
#[Group('openapi')]
final class DeclaredWriteRefusalsTest extends Orchestra
{
    use InteractsWithOpenApiDocument;

    /**
     * The writes whose `403` a refused detachment adds codes to.
     */
    private const DETACHING_WRITES = [
        ['/notes/{id}', 'patch'],
        ['/notes/{id}/relationships/owner', 'patch'],
        ['/notes/{id}/relationships/labels', 'patch'],
    ];

    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, WriteRefusalsServiceProvider::class];
    }

    #[Test]
    #[DefineEnvironment('neverRefuses')]
    public function aPersisterDeclaringNoWriteRefusalsKeepsTheirCodesOutOfTheDocument(): void
    {
        $document = $this->document();

        foreach (self::DETACHING_WRITES as [$path, $method]) {
            self::assertNotContains('FULL_REPLACEMENT_PROHIBITED', $this->errorCodes($document, $path, $method, '403'), $path);
            self::assertNotContains('REMOVAL_PROHIBITED', $this->errorCodes($document, $path, $method, '403'), $path);
        }
        self::assertNotContains('REMOVAL_PROHIBITED', $this->errorCodes($document, '/notes/{id}/relationships/labels', 'delete', '403'));
        self::assertNotContains('RESOURCE_NOT_FOUND', $this->errorCodes($document, '/notes', 'post', '404'));
    }

    #[Test]
    #[DefineEnvironment('refuses')]
    public function aPersisterDeclaringWriteRefusalsKeepsTheirCodesInTheDocument(): void
    {
        $this->assertOffersEveryWriteRefusal($this->document());
    }

    #[Test]
    public function aPersisterThatDeclaresNothingOffersEveryWriteRefusal(): void
    {
        $this->assertOffersEveryWriteRefusal($this->document());
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function neverRefuses($app): void
    {
        $this->persister($app, 'never');
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function refuses($app): void
    {
        $this->persister($app, 'refuses');
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    private function persister($app, string $which): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app->make('config');
        $config->set('testing.write_refusals', $which);
    }

    /**
     * @param array<string, mixed> $document
     */
    private function assertOffersEveryWriteRefusal(array $document): void
    {
        foreach (self::DETACHING_WRITES as [$path, $method]) {
            self::assertContains('FULL_REPLACEMENT_PROHIBITED', $this->errorCodes($document, $path, $method, '403'), $path);
        }
        self::assertContains('REMOVAL_PROHIBITED', $this->errorCodes($document, '/notes/{id}', 'patch', '403'));
        self::assertContains('REMOVAL_PROHIBITED', $this->errorCodes($document, '/notes/{id}/relationships/labels', 'delete', '403'));
        self::assertContains('RESOURCE_NOT_FOUND', $this->errorCodes($document, '/notes', 'post', '404'));
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        return $this->resolve(DocumentFactory::class)->forServer('default')->toArray();
    }

    /**
     * The error codes the `$status` response of an operation gives examples for, through
     * its shared response component or inline.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function errorCodes(array $document, string $path, string $method, string $status): array
    {
        $response = $this->arrayAt($document, 'paths', $path, $method, 'responses', $status);
        $ref = $response['$ref'] ?? null;
        if (\is_string($ref)) {
            $response = $this->arrayAt($document, 'components', 'responses', \substr($ref, \strlen('#/components/responses/')));
        }
        $examples = $this->arrayAt($response, 'content', 'application/vnd.api+json')['examples'] ?? [];
        self::assertIsArray($examples);

        return \array_map(strval(...), \array_keys($examples));
    }
}
