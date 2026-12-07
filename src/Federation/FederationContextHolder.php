<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Remote\FederationContext;

/**
 * The {@see FederationContext} of the request being handled: the inbound headers every read
 * from an owner forwards. The {@see CaptureFederationContext} middleware fills it on each
 * JSON:API request, so a read made where no request is passed, such as `fetchOne()` or
 * `fetchMany()`, still carries the caller's credentials.
 */
final class FederationContextHolder
{
    private ?FederationContext $context = null;

    public function set(?FederationContext $context): void
    {
        $this->context = $context;
    }

    /**
     * The current request's context, or one that forwards nothing outside a request.
     */
    public function current(): FederationContext
    {
        return $this->context ?? FederationContext::none();
    }
}
