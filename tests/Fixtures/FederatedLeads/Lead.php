<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads;

use haddowg\JsonApi\Remote\RemoteResourceObject;

/**
 * A local lead holding a campaign the `crm` owner serves and an invoice the `billing`
 * owner serves, each as the remote resource's identifier, and the local agent it is
 * assigned to. Its source campaign is the same campaign under a second relation.
 *
 * @internal
 */
final class Lead
{
    public ?RemoteResourceObject $sourceCampaign;

    public function __construct(
        public string $id = '',
        public string $name = '',
        public ?RemoteResourceObject $campaign = null,
        public ?RemoteResourceObject $invoice = null,
        public ?Agent $agent = null,
    ) {
        $this->sourceCampaign = $campaign;
    }
}
