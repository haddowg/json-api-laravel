<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Remote\InProcessTransport;
use haddowg\JsonApi\Remote\RemoteTransportInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Reads `jsonapi.federation.owners` and builds the transport it describes: HTTP through
 * Laravel's `Http` client for an owner with a `base_uri`, core's in-process transport for one
 * with a `handler`.
 *
 * @internal
 */
final class FederationConfig
{
    /**
     * Each configured owner, checked: exactly one of `base_uri` and `handler`, and timeouts
     * that are numbers of seconds.
     *
     * @param array<string, mixed> $federation the `jsonapi.federation` block
     *
     * @return array<string, array{base_uri: ?string, handler: ?string, timeout: float|null, connect_timeout: float|null}>
     *
     * @throws \LogicException on an owner entry of the wrong shape
     */
    public static function owners(array $federation): array
    {
        $owners = [];
        foreach (\is_array($federation['owners'] ?? null) ? $federation['owners'] : [] as $name => $owner) {
            $name = (string) $name;
            if (!\is_array($owner)) {
                throw new \LogicException(\sprintf('jsonapi.federation.owners.%s must be an array with a base_uri or a handler.', $name));
            }
            $baseUri = \is_string($owner['base_uri'] ?? null) && $owner['base_uri'] !== '' ? $owner['base_uri'] : null;
            $handler = \is_string($owner['handler'] ?? null) && $owner['handler'] !== '' ? $owner['handler'] : null;
            if (($baseUri === null) === ($handler === null)) {
                throw new \LogicException(\sprintf('jsonapi.federation.owners.%s needs exactly one of base_uri and handler.', $name));
            }

            $owners[$name] = [
                'base_uri' => $baseUri,
                'handler' => $handler,
                'timeout' => self::seconds($owner, 'timeout', $name),
                'connect_timeout' => self::seconds($owner, 'connect_timeout', $name),
            ];
        }

        return $owners;
    }

    /**
     * @param array<string, array{base_uri: ?string, handler: ?string, timeout: float|null, connect_timeout: float|null}> $owners
     *
     * @throws \LogicException when a descriptor names an owner no entry configures
     */
    public static function assertOwnersConfigured(RemoteTypeRegistry $types, array $owners): void
    {
        foreach ($types->owners() as $owner => $type) {
            if (!isset($owners[$owner])) {
                throw new \LogicException(\sprintf('The remote type "%s" is owned by "%s", which jsonapi.federation.owners does not configure. Give it a base_uri or a handler.', $type, $owner));
            }
        }
    }

    /**
     * Each HTTP owner's base URI, which the remote provider counts in the URL limit.
     *
     * @param array<string, array{base_uri: ?string, handler: ?string, timeout: float|null, connect_timeout: float|null}> $owners
     *
     * @return array<string, string>
     */
    public static function baseUris(array $owners): array
    {
        $uris = [];
        foreach ($owners as $name => $owner) {
            if ($owner['base_uri'] !== null) {
                $uris[$name] = $owner['base_uri'];
            }
        }

        return $uris;
    }

    /**
     * The transport every remote read goes through: the class `$transport` names, else the
     * one `$owners` describes.
     *
     * @param array<string, array{base_uri: ?string, handler: ?string, timeout: float|null, connect_timeout: float|null}> $owners
     *
     * @throws \LogicException when a named class isn't a transport or a handler isn't a request handler
     */
    public static function transport(Container $app, ?string $transport, array $owners): RemoteTransportInterface
    {
        if ($transport !== null) {
            $instance = $app->make($transport);
            if (!$instance instanceof RemoteTransportInterface) {
                throw new \LogicException(\sprintf('jsonapi.federation.transport must name a %s, got %s.', RemoteTransportInterface::class, \get_debug_type($instance)));
            }

            return $instance;
        }

        $http = [];
        $handlers = [];
        foreach ($owners as $name => $owner) {
            if ($owner['handler'] !== null) {
                $handler = $app->make($owner['handler']);
                if (!$handler instanceof RequestHandlerInterface) {
                    throw new \LogicException(\sprintf('jsonapi.federation.owners.%s.handler must name a %s, got %s.', $name, RequestHandlerInterface::class, \get_debug_type($handler)));
                }
                $handlers[$name] = $handler;

                continue;
            }

            $http[$name] = ['base_uri' => (string) $owner['base_uri'], 'timeout' => $owner['timeout'], 'connect_timeout' => $owner['connect_timeout']];
        }

        $routes = [];
        if ($http !== []) {
            $transport = new HttpRemoteTransport($http, static fn(): Factory => $app->make(Factory::class));
            foreach (\array_keys($http) as $name) {
                $routes[$name] = $transport;
            }
        }
        if ($handlers !== []) {
            $transport = new InProcessTransport($handlers, new Psr17Factory());
            foreach (\array_keys($handlers) as $name) {
                $routes[$name] = $transport;
            }
        }

        return new OwnerRoutingTransport($routes);
    }

    /**
     * @param array<mixed> $owner
     */
    private static function seconds(array $owner, string $key, string $name): ?float
    {
        $value = $owner[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!\is_int($value) && !\is_float($value) || $value < 0) {
            throw new \LogicException(\sprintf('jsonapi.federation.owners.%s.%s must be a number of seconds or null.', $name, $key));
        }

        return (float) $value;
    }
}
