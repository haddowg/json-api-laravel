<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\Federation;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The owner `catalog` of the admin server's remote `favorites`: the default server, served in
 * process by another application instance through
 * {@see \haddowg\JsonApiLaravel\Federation\ApplicationRequestHandler}. The application that
 * builds it binds it with that handler. A test can take the owner down, when it answers `503`.
 */
final class CatalogOwner implements RequestHandlerInterface
{
    public bool $down = false;

    public function __construct(private readonly RequestHandlerInterface $owner) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->down ? new Response(503) : $this->owner->handle($request);
    }
}
