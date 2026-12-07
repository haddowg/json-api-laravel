<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApiLaravel\Operation\TargetResolver;
use haddowg\JsonApiLaravel\Server\ServerRegistry;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * The remote types each server registers, read from the descriptor files named under
 * `jsonapi.federation.remote_types`, and the server the current request runs on.
 *
 * One data provider registry serves every server, and a type can be remote on one server
 * and owned by another in the same application. The remote provider asks this registry
 * which server a read is for before it claims a type.
 */
final class RemoteTypeRegistry
{
    /**
     * @var array<string, list<string>>|null
     */
    private ?array $files = null;

    /**
     * @var array<string, array<string, RemoteTypeDescriptor>>
     */
    private array $loaded = [];

    /**
     * @var list<string>
     */
    private array $scopes = [];

    /**
     * @param array<string, list<string>|string> $paths   server name => its descriptor files or directories of *.json descriptors
     * @param list<string>                       $servers every configured server
     * @param (\Closure(): ?Request)|null        $request the request being handled, whose route names its server
     */
    public function __construct(
        private readonly array $paths = [],
        private readonly array $servers = [ServerRegistry::DEFAULT_SERVER],
        private readonly ?\Closure $request = null,
    ) {}

    /**
     * Whether any server registers a remote type.
     */
    public function isEmpty(): bool
    {
        foreach ($this->files() as $files) {
            if ($files !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * The names of the servers that register remote types.
     *
     * @return list<string>
     */
    public function servers(): array
    {
        return \array_keys(\array_filter($this->files(), static fn(array $files): bool => $files !== []));
    }

    /**
     * The remote types `$server` registers, keyed by type.
     *
     * @return array<string, RemoteTypeDescriptor>
     *
     * @throws \LogicException when a server registers one type twice
     */
    public function descriptors(string $server): array
    {
        if (!isset($this->loaded[$server])) {
            $descriptors = [];
            $from = [];
            foreach ($this->files()[$server] ?? [] as $file) {
                $descriptor = RemoteTypeDescriptor::fromFile($file);
                if (isset($descriptors[$descriptor->type])) {
                    throw new \LogicException(\sprintf('The server "%s" registers the remote type "%s" twice, from "%s" and "%s".', $server, $descriptor->type, $from[$descriptor->type], $file));
                }
                $descriptors[$descriptor->type] = $descriptor;
                $from[$descriptor->type] = $file;
            }
            $this->loaded[$server] = $descriptors;
        }

        return $this->loaded[$server];
    }

    /**
     * The descriptor `$server` registers `$type` from, or `null` when the type isn't
     * remote there.
     */
    public function descriptor(string $server, string $type): ?RemoteTypeDescriptor
    {
        return $this->descriptors($server)[$type] ?? null;
    }

    /**
     * Whether any server registers `$type` as a remote type.
     */
    public function isRemoteAnywhere(string $type): bool
    {
        foreach ($this->servers() as $server) {
            if ($this->descriptor($server, $type) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every owner a descriptor names, each with one remote type it owns.
     *
     * @return array<string, string>
     */
    public function owners(): array
    {
        $owners = [];
        foreach ($this->servers() as $server) {
            foreach ($this->descriptors($server) as $descriptor) {
                $owners[$descriptor->owner] ??= $descriptor->type;
            }
        }

        return $owners;
    }

    /**
     * Runs `$run` as work for `$server`, so the remote provider claims that server's remote
     * types outside a request, as `jsonapi:optimize` checking one server at a time needs.
     *
     * @template T
     *
     * @param callable(): T $run
     *
     * @return T
     */
    public function on(string $server, callable $run): mixed
    {
        $this->scopes[] = $server;
        try {
            return $run();
        } finally {
            \array_pop($this->scopes);
        }
    }

    /**
     * The server {@see on()} runs work for, else the one the matched JSON:API route belongs
     * to, or `null` outside both.
     */
    public function currentServer(): ?string
    {
        if ($this->scopes !== []) {
            return $this->scopes[\count($this->scopes) - 1];
        }

        $request = $this->request !== null ? ($this->request)() : null;
        $route = $request?->route();
        if (!$route instanceof Route || (!isset($route->defaults[TargetResolver::TYPE_ATTRIBUTE]) && !isset($route->defaults[TargetResolver::SERVER_ATTRIBUTE]))) {
            return null;
        }

        $name = $route->defaults[TargetResolver::SERVER_ATTRIBUTE] ?? null;

        return \is_string($name) && $name !== '' ? $name : ServerRegistry::DEFAULT_SERVER;
    }

    /**
     * Each server's descriptor files, checked once: a directory names its *.json files in
     * name order.
     *
     * @return array<string, list<string>>
     *
     * @throws \LogicException when a path names no file or directory, or a server isn't configured
     */
    private function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }

        $files = [];
        foreach ($this->paths as $server => $paths) {
            if (!\in_array($server, $this->servers, true)) {
                throw new \LogicException(\sprintf('jsonapi.federation.remote_types names the server "%s", which is not configured.', $server));
            }

            $files[$server] = [];
            foreach (\is_array($paths) ? $paths : [$paths] as $path) {
                if (\is_dir($path)) {
                    $found = \glob(\rtrim($path, '/') . '/*.json') ?: [];
                    \sort($found, \SORT_STRING);
                    \array_push($files[$server], ...$found);

                    continue;
                }
                if (!\is_file($path)) {
                    throw new \LogicException(\sprintf('The remote type descriptor path "%s" is neither a file nor a directory.', $path));
                }
                $files[$server][] = $path;
            }
        }

        return $this->files = $files;
    }
}
