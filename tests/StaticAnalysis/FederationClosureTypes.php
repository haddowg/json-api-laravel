<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\StaticAnalysis;

use haddowg\JsonApiLaravel\Federation\ApplicationRequestHandler;
use haddowg\JsonApiLaravel\Federation\RemoteTypeRegistry;
use Illuminate\Contracts\Foundation\Application;

/**
 * Never executed. The closures an application hands the federation services: the factory an
 * in-process owner's application is built by on first use, and the work run for one server's
 * remote types outside a request. phpstan-hooks.neon analyses it with PHPStan's default
 * settings, as an application would.
 */
final class FederationClosureTypes
{
    public static function owner(Application $application): ApplicationRequestHandler
    {
        return new ApplicationRequestHandler(static fn(): Application => $application, '/catalog');
    }

    public static function warm(RemoteTypeRegistry $types): bool
    {
        return $types->on('admin', static fn(): bool => $types->currentServer() === 'admin');
    }
}
