<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\Federation;

use haddowg\JsonApiLaravel\DataProvider\DataProviderInterface;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads\FederatedLeadsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads\SlowProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The HTTP transport against real owners: each test starts `crm` and `billing` as `php -S`
 * servers that sleep before they answer, and times a request. It measures wall-clock time,
 * so it is left out of the default run: run it with `vendor/bin/phpunit --group sockets`.
 *
 * @internal
 */
#[CoversNothing]
#[Group('federation')]
#[Group('sockets')]
final class FederatedReadsOverSocketsTest extends Orchestra
{
    private const int DELAY_MS = 400;

    /** @var list<resource> */
    private array $servers = [];

    /** @var array<string, array{base_uri: string, timeout?: float}> */
    private array $owners = [];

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
        $config->set('jsonapi.federation.owners', $this->owners);
    }

    protected function setUp(): void
    {
        $this->owners = [
            'crm' => ['base_uri' => $this->serve(self::DELAY_MS)],
            'billing' => ['base_uri' => $this->serve(self::DELAY_MS)],
        ];

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->servers as $server) {
            \proc_terminate($server);
            \proc_close($server);
        }
        $this->servers = [];
    }

    #[Test]
    public function two_owners_of_one_level_answer_in_the_time_of_the_slower(): void
    {
        $elapsed = $this->time('/leads?include=campaign,invoice', ['campaigns:c1', 'campaigns:c2', 'invoices:i1', 'invoices:i2']);

        self::assertLessThan(2 * self::DELAY_MS - 150, $elapsed, \sprintf('took %d ms, not about %d', $elapsed, self::DELAY_MS));
    }

    #[Test]
    public function a_remote_read_runs_while_a_slow_local_relation_loads(): void
    {
        $this->slowAgents(self::DELAY_MS);

        $elapsed = $this->time('/leads?include=campaign,agent', ['agents:a1', 'agents:a2', 'campaigns:c1', 'campaigns:c2']);

        self::assertLessThan(2 * self::DELAY_MS - 150, $elapsed, \sprintf('took %d ms, not about %d', $elapsed, self::DELAY_MS));
    }

    #[Test]
    public function an_answer_that_arrives_while_a_local_relation_loads_is_not_timed_out(): void
    {
        // crm answers in 100 ms and has 300 ms to, but the agents take 600 ms to load.
        $this->owners['crm'] = ['base_uri' => $this->serve(100), 'timeout' => 0.3];
        $this->refreshApplication();
        $this->slowAgents(600);

        $this->time('/leads?include=campaign,agent', ['agents:a1', 'agents:a2', 'campaigns:c1', 'campaigns:c2']);
    }

    private function slowAgents(int $delayMs): void
    {
        $agents = $this->app?->make(FederatedLeadsServiceProvider::AGENTS);
        self::assertInstanceOf(DataProviderInterface::class, $agents);
        JsonApi::provider(new SlowProvider($agents, $delayMs), 10);
    }

    /**
     * Reads `$uri` once to warm up, then again, asserts what it included, and returns how
     * long the second read took in milliseconds.
     *
     * @param list<string> $included
     */
    private function time(string $uri, array $included): int
    {
        $this->get('/leads/1', ['Accept' => 'application/vnd.api+json'])->assertOk();

        $start = \hrtime(true);
        $response = $this->get($uri, ['Accept' => 'application/vnd.api+json']);
        $elapsed = (int) ((\hrtime(true) - $start) / 1_000_000);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $keys = [];
        $resources = $response->json('included');
        foreach (\is_array($resources) ? $resources : [] as $resource) {
            if (\is_array($resource) && \is_string($resource['type'] ?? null) && \is_string($resource['id'] ?? null)) {
                $keys[] = $resource['type'] . ':' . $resource['id'];
            }
        }
        \sort($keys);
        self::assertSame($included, $keys);

        return $elapsed;
    }

    /**
     * Starts an owner on a free local port that sleeps `$delayMs` before each answer, and
     * returns its base URI once it accepts connections.
     */
    private function serve(int $delayMs): string
    {
        $probe = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $address = (string) \stream_socket_get_name($probe, false);
        \fclose($probe);

        $server = \proc_open(
            [\PHP_BINARY, '-S', $address, \dirname(__DIR__, 2) . '/Fixtures/FederatedLeads/owner-server.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['OWNER_DELAY_MS' => (string) $delayMs],
        );
        self::assertIsResource($server);
        $this->servers[] = $server;

        $deadline = \microtime(true) + 5;
        while (\microtime(true) < $deadline) {
            $connection = @\stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if ($connection !== false) {
                \fclose($connection);

                return 'http://' . $address;
            }
            \usleep(20_000);
        }

        self::fail('The owner on ' . $address . ' did not start.');
    }
}
