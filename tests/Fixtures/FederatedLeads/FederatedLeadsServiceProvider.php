<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads;

use haddowg\JsonApi\Remote\RemoteResourceObject;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Serves local {@see LeadResource} leads and {@see AgentResource} agents from the in-memory
 * provider. Each lead relates to `campaigns`, which the `crm` owner serves, to `invoices`,
 * which the `billing` owner serves, and to its local agent, which relates to an invoice
 * too. The test registers the remote types and the transport.
 *
 * @internal
 */
final class FederatedLeadsServiceProvider extends ServiceProvider
{
    /**
     * The container key of the agents' provider, for a test to wrap.
     */
    public const string AGENTS = 'federated-leads.agents';

    public function register(): void
    {
        JsonApi::register([LeadResource::class, AgentResource::class]);

        $ada = new Agent('a1', 'Ada', RemoteResourceObject::identifier('invoices', 'ai1'));
        $alan = new Agent('a2', 'Alan', RemoteResourceObject::identifier('invoices', 'ai2'));

        JsonApi::provider(new InMemoryDataProvider('leads', [
            '1' => new Lead('1', 'Ada', RemoteResourceObject::identifier('campaigns', 'c1'), RemoteResourceObject::identifier('invoices', 'i1'), $ada),
            '2' => new Lead('2', 'Grace', RemoteResourceObject::identifier('campaigns', 'c2'), RemoteResourceObject::identifier('invoices', 'i2'), $alan),
            '3' => new Lead('3', 'Edsger', RemoteResourceObject::identifier('campaigns', 'c1'), agent: $ada),
        ], identify: static fn(object $lead): string => $lead instanceof Lead ? $lead->id : ''));

        $agents = new InMemoryDataProvider('agents', ['a1' => $ada, 'a2' => $alan], identify: static fn(object $agent): string => $agent instanceof Agent ? $agent->id : '');
        $this->app->instance(self::AGENTS, $agents);
        JsonApi::provider($agents);
    }
}
