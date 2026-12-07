<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads;

use haddowg\JsonApi\Remote\RemoteResourceObject;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Serves local {@see LeadResource} leads from the in-memory provider. Each lead relates to
 * `campaigns`, which the `crm` owner serves, and to `invoices`, which the `billing` owner
 * serves. The test registers the remote types and the transport.
 *
 * @internal
 */
final class FederatedLeadsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([LeadResource::class]);

        JsonApi::provider(new InMemoryDataProvider('leads', [
            '1' => new Lead('1', 'Ada', RemoteResourceObject::identifier('campaigns', 'c1'), RemoteResourceObject::identifier('invoices', 'i1')),
            '2' => new Lead('2', 'Grace', RemoteResourceObject::identifier('campaigns', 'c2'), RemoteResourceObject::identifier('invoices', 'i2')),
            '3' => new Lead('3', 'Edsger', RemoteResourceObject::identifier('campaigns', 'c1')),
        ], identify: static fn(object $lead): string => $lead instanceof Lead ? $lead->id : ''));
    }
}
