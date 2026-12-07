<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\Federation;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads\FederatedLeadsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads\RecordingOwnersTransport;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * One include level's reads to two owners go out together: `leads` relate to `campaigns`
 * from `crm` and `invoices` from `billing`, and the {@see RecordingOwnersTransport}
 * records when each read starts and completes.
 *
 * @internal
 */
#[CoversNothing]
#[Group('federation')]
#[Group('spec:fetching-includes')]
final class FederatedIncludeLevelTest extends Orchestra
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, FederatedLeadsServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.base_uri', 'https://example.test');
        $config->set('jsonapi.servers.default.prefix', '');
        $config->set('jsonapi.federation.remote_types', ['default' => [\dirname(__DIR__, 2) . '/Fixtures/FederatedLeads/remote']]);
        $config->set('jsonapi.federation.transport', RecordingOwnersTransport::class);
        $app->singleton(RecordingOwnersTransport::class);
    }

    #[Test]
    public function one_levels_reads_to_two_owners_are_in_flight_together(): void
    {
        $transport = $this->transport();

        $response = $this->read('/leads?include=campaign,invoice');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, $transport->calls, 'both reads go to the transport in one call');
        self::assertSame([
            'start crm /campaigns?filter[id]=c1,c2',
            'start billing /invoices?filter[id]=i1,i2',
            'complete crm /campaigns?filter[id]=c1,c2',
            'complete billing /invoices?filter[id]=i1,i2',
        ], $transport->events);
        self::assertSame(['campaigns:c1', 'campaigns:c2', 'invoices:i1', 'invoices:i2'], self::included($response));
    }

    #[Test]
    public function each_level_below_goes_out_together_too(): void
    {
        $transport = $this->transport();

        // The second level reads each owner's targets of the other owner's resources.
        $response = $this->read('/leads?include=campaign.invoice,invoice.campaign');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(2, $transport->calls, 'one transport call per level');
        self::assertSame([
            'start crm /campaigns?filter[id]=c1,c2',
            'start billing /invoices?filter[id]=i1,i2',
            'complete crm /campaigns?filter[id]=c1,c2',
            'complete billing /invoices?filter[id]=i1,i2',
            'start billing /invoices?filter[id]=for-c1,for-c2',
            'start crm /campaigns?filter[id]=for-i1,for-i2',
            'complete billing /invoices?filter[id]=for-c1,for-c2',
            'complete crm /campaigns?filter[id]=for-i1,for-i2',
        ], $transport->events);
        self::assertSame([
            'campaigns:c1', 'campaigns:c2', 'campaigns:for-i1', 'campaigns:for-i2',
            'invoices:for-c1', 'invoices:for-c2', 'invoices:i1', 'invoices:i2',
        ], self::included($response));
    }

    #[Test]
    public function a_local_relation_reaches_the_next_level_with_the_remote_ones(): void
    {
        $transport = $this->transport();

        // The local agent's invoice and the remote campaign's invoice are both a level down.
        $response = $this->read('/leads?include=agent.invoice,campaign.invoice');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(2, $transport->calls, 'one transport call per level');
        self::assertSame([
            'start crm /campaigns?filter[id]=c1,c2',
            'complete crm /campaigns?filter[id]=c1,c2',
            'start billing /invoices?filter[id]=ai1,ai2',
            'start billing /invoices?filter[id]=for-c1,for-c2',
            'complete billing /invoices?filter[id]=ai1,ai2',
            'complete billing /invoices?filter[id]=for-c1,for-c2',
        ], $transport->events);
        self::assertSame([
            'agents:a1', 'agents:a2', 'campaigns:c1', 'campaigns:c2',
            'invoices:ai1', 'invoices:ai2', 'invoices:for-c1', 'invoices:for-c2',
        ], self::included($response));
    }

    #[Test]
    public function a_read_two_relations_queue_goes_out_once(): void
    {
        $transport = $this->transport();

        $response = $this->read('/leads?include=campaign,sourceCampaign');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['start crm /campaigns?filter[id]=c1,c2', 'complete crm /campaigns?filter[id]=c1,c2'], $transport->events);
        self::assertSame(['campaigns:c1', 'campaigns:c2'], self::included($response));
    }

    #[Test]
    public function a_read_outside_an_include_level_goes_out_at_once(): void
    {
        $transport = $this->transport();

        $response = $this->read('/leads/1/campaign');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, $transport->calls);
        self::assertSame(['start crm /campaigns?filter[id]=c1', 'complete crm /campaigns?filter[id]=c1'], $transport->events);
    }

    private function transport(): RecordingOwnersTransport
    {
        $transport = $this->app?->make(RecordingOwnersTransport::class);
        self::assertInstanceOf(RecordingOwnersTransport::class, $transport);
        $transport->reset();

        return $transport;
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function read(string $uri): TestResponse
    {
        return $this->get($uri, ['Accept' => 'application/vnd.api+json']);
    }

    /**
     * The `type:id` of every included resource, sorted.
     *
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return list<string>
     */
    private static function included(TestResponse $response): array
    {
        $keys = [];
        $included = $response->json('included');
        foreach (\is_array($included) ? $included : [] as $resource) {
            if (\is_array($resource) && \is_string($resource['type'] ?? null) && \is_string($resource['id'] ?? null)) {
                $keys[] = $resource['type'] . ':' . $resource['id'];
            }
        }
        \sort($keys);

        return $keys;
    }
}
