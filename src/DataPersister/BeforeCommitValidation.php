<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataPersister;

use haddowg\JsonApi\Exception\BeforeCommitValidationFailed;
use haddowg\JsonApi\Exception\JsonApiExceptionInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Event\BeforeCommitEvent;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\NamesParentsToValidateInterface;
use haddowg\JsonApiLaravel\Hook\ValidatesBeforeCommitInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;

/**
 * Collects the entities a write touches and checks them once its last write has applied,
 * before the transaction commits.
 *
 * Every write {@see WriteTransaction} runs opens a scope, and so does an Atomic Operations
 * batch. The handler records each entity it creates, updates or mutates a relationship of,
 * the parents a {@see NamesParentsToValidateInterface} resource names for it, and each
 * entity it deletes; a hook or an action queues more. An entity is checked when its type's
 * resource implements {@see ValidatesBeforeCommitInterface} or the request named or queued
 * it; the writes of any other entity are only tracked, so a check of it named later points at
 * the operation that wrote it. A scope inside another hands its entities to the outer one,
 * and the outermost scope checks them, in the order they joined the checks, by dispatching a
 * {@see BeforeCommitEvent} for each entity the request did not delete. The failures of every check are collected into one
 * {@see BeforeCommitValidationFailed}, located in the batch or the single write.
 *
 * An Eloquent model has no identity map, so two instances of one row are one entity here:
 * an entity is the same object, or a model with the same connection, table and key. The
 * check receives the most recent instance of it the request handled.
 *
 * It is a singleton like {@see AfterCommit}, and the handler resets it at the start of each
 * outermost dispatch.
 *
 * @internal
 */
final class BeforeCommitValidation
{
    /**
     * The open scopes, innermost last.
     *
     * @var list<array{batch: bool, transactional: bool, entries: list<BeforeCommitEntry>, index: array<string, int>, checked: list<int>}>
     */
    private array $scopes = [];

    /**
     * The index of the batch operation running, and the `lid` its `add` carries.
     */
    private ?int $operation = null;

    private ?string $lid = null;

    /**
     * Whether the checks are running, so an entity a check queues was named by no operation.
     */
    private bool $checking = false;

    /**
     * The class each type's persister instantiates, by server and type.
     *
     * @var array<int, array<string, ?string>>
     */
    private array $classes = [];

    /**
     * @param (\Closure(string): Server)|null                    $servers  resolves a server by name
     * @param (\Closure(): array<string, class-string>)|null $modelMap the declared type-to-model map
     */
    public function __construct(
        private readonly ?Dispatcher $dispatcher = null,
        private readonly ?DataPersisterRegistry $persisters = null,
        private readonly ?\Closure $servers = null,
        private readonly ?\Closure $modelMap = null,
    ) {}

    /**
     * Opens a scope for a write or a batch.
     */
    public function open(bool $batch, bool $transactional): void
    {
        $this->scopes[] = ['batch' => $batch, 'transactional' => $transactional, 'entries' => [], 'index' => [], 'checked' => []];
    }

    /**
     * Moves the batch's cursor to the operation at `$index`, whose `add` carries `$lid`.
     */
    public function atOperation(?int $index, ?string $lid = null): void
    {
        $this->operation = $index;
        $this->lid = $lid;
    }

    /**
     * Records an entity the request created, updated or mutated a relationship of.
     */
    public function written(object $entity, string $type, Server $server, string $serverName, JsonApiRequestInterface $request, bool $primary, bool $created = false): void
    {
        $checked = $server->hasResourceFor($type) && $server->resourceFor($type) instanceof ValidatesBeforeCommitInterface;
        $entry = $this->entry($entity, $type, $server, $serverName, $request, $checked);
        if ($this->operation !== null) {
            $entry->writtenBy = $this->operation;
            if ($created && $this->lid !== null) {
                $entry->lid = $this->lid;
            }
        }
        $entry->primary = $entry->primary || $primary;
    }

    /**
     * Records an entity the request is about to delete, so it is never checked.
     */
    public function deleted(object $entity, string $type, ?Server $server, string $serverName, JsonApiRequestInterface $request): void
    {
        $this->entry($entity, $type, $server, $serverName, $request, false)->deleted = true;
    }

    /**
     * Queues an entity the request did not write itself, such as one an action or a hook
     * changed.
     *
     * @throws \LogicException outside a write
     */
    public function queue(object $entity, ?Server $server, string $serverName, JsonApiRequestInterface $request): void
    {
        $entry = $this->entry($entity, null, $server, $serverName, $request, true);
        if (!$this->checking) {
            $entry->namedBy ??= $this->operation;
        }
    }

    /**
     * The parents `$type`'s resource names for `$entity`, or none when it names none.
     *
     * @return list<object>
     */
    public function parentsOf(object $entity, string $type, Server $server, string $serverName, JsonApiRequestInterface $request): array
    {
        $resource = $server->hasResourceFor($type) ? $server->resourceFor($type) : null;
        if (!$resource instanceof NamesParentsToValidateInterface) {
            return [];
        }

        $parents = [];
        foreach ($resource->parentsToValidate($entity, new HookContext($request, $serverName, $type, beforeCommit: $this)) as $parent) {
            $parents[] = $parent;
        }

        return $parents;
    }

    /**
     * Queues the parents `$type`'s resource names for `$entity`.
     *
     * @param list<object>|null $parents parents already read, or null to read them now
     */
    public function nameParents(object $entity, string $type, Server $server, string $serverName, JsonApiRequestInterface $request, ?array $parents = null): void
    {
        foreach ($parents ?? $this->parentsOf($entity, $type, $server, $serverName, $request) as $parent) {
            $this->queue($parent, $server, $serverName, $request);
        }
    }

    /**
     * Whether `$type`'s resource names parents to check.
     */
    public function namesParents(Server $server, string $type): bool
    {
        return $server->hasResourceFor($type) && $server->resourceFor($type) instanceof NamesParentsToValidateInterface;
    }

    /**
     * Refuses, before anything is written, a write of a type that is checked before commit
     * when its persister can't roll the write back.
     *
     * @throws \LogicException
     */
    public function assertTransactional(Server $server, string $type, DataPersisterInterface $persister): void
    {
        $resource = $server->hasResourceFor($type) ? $server->resourceFor($type) : null;
        if (($resource instanceof ValidatesBeforeCommitInterface || $resource instanceof NamesParentsToValidateInterface)
            && !$persister instanceof TransactionalDataPersisterInterface) {
            throw self::notTransactional($type, $persister::class);
        }
    }

    /**
     * Checks every entity the outermost scope collected; a no-op inside another scope.
     *
     * @throws BeforeCommitValidationFailed when a check fails
     */
    public function validate(): void
    {
        if (\count($this->scopes) !== 1) {
            return;
        }

        $errors = [];
        $headers = null;
        $first = null;
        $this->checking = true;
        try {
            // A check may queue more entities into this scope, so the loop reads it afresh.
            for ($i = 0; $i < \count($this->scopes[0]['checked']); ++$i) {
                $entry = $this->scopes[0]['entries'][$this->scopes[0]['checked'][$i]];
                if ($entry->deleted) {
                    continue;
                }

                $server = $entry->server ??= $this->server($entry->serverName);
                $type = $entry->type ??= $this->typeOf($entry->entity, $server);
                if (!$this->scopes[0]['transactional']) {
                    throw self::notTransactional($type, null);
                }

                try {
                    $this->check($entry, $type, $server);
                } catch (JsonApiExceptionInterface $exception) {
                    $located = $this->locate($exception, $entry, $type, $server);
                    $errors = [...$errors, ...$located->getErrors()];
                    $headers ??= $located->responseHeaders();
                    $first ??= $exception;
                }
            }
        } finally {
            $this->checking = false;
        }

        if ($errors !== []) {
            /** @var non-empty-list<Error> $errors */
            throw new BeforeCommitValidationFailed($errors, $headers ?? [], previous: $first instanceof \Throwable ? $first : null);
        }
    }

    /**
     * Closes the innermost scope after its write committed, handing its entities to the
     * scope around it.
     */
    public function commit(): void
    {
        $scope = \array_pop($this->scopes);
        $outer = \array_key_last($this->scopes);
        if ($scope === null || $outer === null) {
            $this->atOperation(null);

            return;
        }

        // The checked entries move first, in the order they joined the checks.
        foreach ($scope['checked'] as $position) {
            $this->merge($outer, $scope['entries'][$position]);
        }
        foreach ($scope['entries'] as $entry) {
            if (!$entry->checked) {
                $this->merge($outer, $entry);
            }
        }
    }

    /**
     * Closes the innermost scope after its write rolled back, dropping its entities.
     */
    public function discard(): void
    {
        \array_pop($this->scopes);
        if ($this->scopes === []) {
            $this->atOperation(null);
        }
    }

    /**
     * Drops every open scope.
     */
    public function reset(): void
    {
        $this->scopes = [];
        $this->atOperation(null);
    }

    private function check(BeforeCommitEntry $entry, string $type, Server $server): void
    {
        $context = new HookContext($entry->request, $entry->serverName, $type, beforeCommit: $this);
        if ($this->dispatcher !== null) {
            $this->dispatcher->dispatch(new BeforeCommitEvent($type, $entry->entity, $context));

            return;
        }

        $resource = $server->hasResourceFor($type) ? $server->resourceFor($type) : null;
        if ($resource instanceof ValidatesBeforeCommitInterface) {
            $resource->validateBeforeCommit($entry->entity, $context);
        }
    }

    private function locate(JsonApiExceptionInterface $exception, BeforeCommitEntry $entry, string $type, Server $server): BeforeCommitValidationFailed
    {
        $identifier = $entry->lid !== null
            ? new ResourceIdentifier($type, lid: $entry->lid)
            : new ResourceIdentifier($type, id: $server->serializerFor($type)->getId($entry->entity));

        return $this->scopes[0]['batch']
            ? BeforeCommitValidationFailed::inBatch($exception, $identifier, $entry->writtenBy, $entry->namedBy)
            : BeforeCommitValidationFailed::inSingleWrite($exception, $identifier, $entry->primary);
    }

    /**
     * The innermost scope's entry for `$entity`, recorded now when it has none.
     */
    private function entry(object $entity, ?string $type, ?Server $server, string $serverName, JsonApiRequestInterface $request, bool $checked): BeforeCommitEntry
    {
        $last = \array_key_last($this->scopes);
        if ($last === null) {
            throw new \LogicException('An entity was queued for validation before commit outside a write, so there is no commit to validate it before.');
        }

        $entry = new BeforeCommitEntry($entity, $type, $server, $serverName, $request);
        $entry->checked = $checked;

        return $this->merge($last, $entry);
    }

    /**
     * Adds `$entry` to the scope at `$at`, folding it into the entry it already holds for the
     * same entity.
     */
    private function merge(int $at, BeforeCommitEntry $entry): BeforeCommitEntry
    {
        $keys = [];
        foreach ($entry->instances as $instance) {
            $keys = [...$keys, ...self::keys($instance)];
        }

        $scope = &$this->scopes[$at];
        $position = null;
        foreach ($keys as $key) {
            if (isset($scope['index'][$key])) {
                $position = $scope['index'][$key];

                break;
            }
        }

        $wasChecked = false;
        if ($position === null) {
            $position = \count($scope['entries']);
            $scope['entries'][] = $entry;
        } else {
            $wasChecked = $scope['entries'][$position]->checked;
            $scope['entries'][$position]->absorb($entry);
        }
        if (!$wasChecked && $scope['entries'][$position]->checked) {
            $scope['checked'][] = $position;
        }

        foreach ($keys as $key) {
            $scope['index'][$key] ??= $position;
        }

        return $scope['entries'][$position];
    }

    /**
     * The keys `$entity` is known by: the object, and the row of a keyed Eloquent model.
     *
     * @return list<string>
     */
    private static function keys(object $entity): array
    {
        $keys = ['o' . \spl_object_id($entity)];
        if ($entity instanceof Model) {
            $key = $entity->getKey();
            if (\is_int($key) || \is_string($key)) {
                $keys[] = 'm' . \serialize([$entity->getConnectionName(), $entity->getTable(), (string) $key]);
            }
        }

        return $keys;
    }

    /**
     * The type `$server` serves `$entity` as: the types the declared type-to-model map, or
     * each type's persister, gives the entity's nearest class, narrowed by each candidate's
     * `getType()` as a polymorphic relation narrows its members.
     *
     * @throws \LogicException when no type, or more than one, serves the entity
     */
    private function typeOf(object $entity, Server $server): string
    {
        $candidates = [];
        for ($class = $entity::class; $class !== false && $candidates === []; $class = \get_parent_class($class)) {
            foreach ($server->resources()->types() as $type) {
                if ($this->classOf($server, $type) === $class) {
                    $candidates[] = $type;
                }
            }
        }

        if (\count($candidates) > 1) {
            $candidates = \array_values(\array_filter(
                $candidates,
                static fn(string $type): bool => $server->serializerFor($type)->getType($entity) === $type,
            ));
        }

        if (\count($candidates) === 1) {
            return $candidates[0];
        }

        throw new \LogicException($candidates === []
            ? \sprintf('An entity of class %s was queued for validation before commit, but no JSON:API type writes that class.', $entity::class)
            : \sprintf(
                'An entity of class %s was queued for validation before commit, but the class is written as several JSON:API types (%s), so its type is ambiguous. Override getType() on those resources to tell them apart.',
                $entity::class,
                \implode(', ', $candidates),
            ));
    }

    private function classOf(Server $server, string $type): ?string
    {
        $classes = &$this->classes[\spl_object_id($server)];
        if (!\is_array($classes) || !\array_key_exists($type, $classes)) {
            $declared = $this->modelMap !== null ? (($this->modelMap)()[$type] ?? null) : null;
            $classes[$type] = $declared ?? ($this->persisters !== null && $this->persisters->supportsType($type)
                ? $this->persisters->forType($type)->instantiate($type)::class
                : null);
        }

        return $classes[$type];
    }

    private function server(string $name): Server
    {
        if ($this->servers === null) {
            throw new \LogicException(\sprintf('No server named "%s" can be resolved to validate before commit.', $name));
        }

        return ($this->servers)($name);
    }

    private static function notTransactional(string $type, ?string $persister): \LogicException
    {
        return new \LogicException(\sprintf(
            'The JSON:API type "%s" is validated before commit, but %s cannot open a transaction, so a failed check would have nothing to roll back. Implement %s on the persister.',
            $type,
            $persister !== null ? 'its data persister ' . $persister : 'the write',
            TransactionalDataPersisterInterface::class,
        ));
    }
}
