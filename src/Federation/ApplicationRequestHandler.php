<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;

/**
 * An owner served by another Laravel application instance in the same process, for core's
 * {@see \haddowg\JsonApi\Remote\InProcessTransport}: each read is handled by that
 * application's HTTP kernel, through its routing, middleware and policies, with no network.
 *
 * The application must be an instance of its own, never the one handling the current
 * request: the package keeps per-request state in container singletons, so a read nested in
 * the same application would overwrite the caller's. The application handling the request
 * is refused. While a read runs, the global container, the facades and Eloquent's
 * connection resolver and event dispatcher point at the owner's application, and they are
 * put back afterwards.
 */
final class ApplicationRequestHandler implements RequestHandlerInterface
{
    private ?Application $resolved = null;

    /**
     * @param Application|\Closure(): Application $application the owner's application, or a closure building it on first use
     * @param string                              $basePath    the path the owner's routes are mounted under, prefixed to each read
     */
    public function __construct(
        private readonly Application|\Closure $application,
        private readonly string $basePath = '',
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $outer = Container::getInstance();
        $facades = Facade::getFacadeApplication();
        $connections = Model::getConnectionResolver();
        $events = Model::getEventDispatcher();

        try {
            $application = $this->application();
            if ($application === $outer) {
                throw new \LogicException('The owner\'s application is handling the request. Serve an in-process owner from an application instance of its own.');
            }

            Container::setInstance($application);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($application);
            if ($application->bound('db')) {
                $resolver = $application->make('db');
                if ($resolver instanceof ConnectionResolverInterface) {
                    Model::setConnectionResolver($resolver);
                }
            }
            if ($application->bound('events')) {
                Model::setEventDispatcher($application->make('events'));
            }

            $kernel = $application->make(Kernel::class);
            $laravelRequest = $this->laravelRequest($request);
            $response = $kernel->handle($laravelRequest);
            $kernel->terminate($laravelRequest, $response);
        } finally {
            Container::setInstance($outer);
            Facade::clearResolvedInstances();
            if ($facades !== null) {
                Facade::setFacadeApplication($facades);
            }
            if ($connections !== null) {
                Model::setConnectionResolver($connections);
            }
            if ($events !== null) {
                Model::setEventDispatcher($events);
            } else {
                Model::unsetEventDispatcher();
            }
        }

        $psr17 = new Psr17Factory();

        return (new PsrHttpFactory($psr17, $psr17, $psr17, $psr17))->createResponse($response);
    }

    private function application(): Application
    {
        if ($this->resolved === null) {
            $application = $this->application;
            $this->resolved = $application instanceof \Closure ? $application() : $application;
        }

        return $this->resolved;
    }

    private function laravelRequest(ServerRequestInterface $request): Request
    {
        $uri = $request->getUri();
        $path = \rtrim($this->basePath, '/') . $uri->getPath();
        $query = $uri->getQuery();

        $server = [];
        foreach ($request->getHeaders() as $name => $values) {
            $server['HTTP_' . \strtoupper(\str_replace('-', '_', (string) $name))] = \implode(', ', $values);
        }

        return Request::create($query === '' ? $path : $path . '?' . $query, $request->getMethod(), [], [], [], $server);
    }
}
