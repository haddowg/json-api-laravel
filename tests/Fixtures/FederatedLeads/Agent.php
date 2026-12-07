<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads;

use haddowg\JsonApi\Remote\RemoteResourceObject;

/**
 * A local agent a lead is assigned to, holding an invoice the `billing` owner serves as the
 * remote resource's identifier.
 *
 * @internal
 */
final class Agent
{
    public function __construct(
        public string $id = '',
        public string $name = '',
        public ?RemoteResourceObject $invoice = null,
    ) {}
}
