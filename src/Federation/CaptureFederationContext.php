<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApiLaravel\DataProvider\RemoteDataProvider;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Captures the headers a read from a remote type's owner forwards (`Authorization`, the W3C
 * trace context and `Accept-Language`) from each JSON:API request, and starts the remote
 * provider's per-request identity map afresh, clearing it again, with any read still started,
 * once the request is handled. The package adds it to every JSON:API route
 * once a server registers a remote type.
 */
final class CaptureFederationContext
{
    public function __construct(
        private readonly FederationContextHolder $holder,
        private readonly RemoteDataProvider $provider,
    ) {}

    /**
     * @param \Closure(Request): Response $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $headers = [];
        foreach (FederationContext::FORWARDED as $name) {
            $value = $request->headers->get($name);
            if ($value !== null) {
                $headers[$name] = $value;
            }
        }

        $this->holder->set(FederationContext::of($headers));
        $this->provider->forget();

        try {
            return $next($request);
        } finally {
            $this->holder->set(null);
            // A long-lived worker keeps neither this request's resources nor a read it left
            // started for the next request.
            $this->provider->forget();
        }
    }
}
