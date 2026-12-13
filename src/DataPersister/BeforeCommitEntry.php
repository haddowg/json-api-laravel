<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataPersister;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Server\Server;

/**
 * One entity {@see BeforeCommitValidation} checks before the write commits, with where the
 * request wrote or named it.
 *
 * @internal
 */
final class BeforeCommitEntry
{
    /**
     * Every instance recorded for this entity, held so their object ids are never reused.
     *
     * @var list<object>
     */
    public array $instances = [];

    /**
     * The index of the batch operation that created or last updated the entity.
     */
    public ?int $writtenBy = null;

    /**
     * The index of the first batch operation that named the entity as a parent or queued it.
     */
    public ?int $namedBy = null;

    /**
     * The `lid` of the batch operation that created the entity.
     */
    public ?string $lid = null;

    /**
     * Whether the entity is the resource a single write's request addresses.
     */
    public bool $primary = false;

    public bool $deleted = false;

    /**
     * Whether the entity is checked: its type is checked before commit, or the request named
     * or queued it. An entry that is not only tracks where the request wrote the entity.
     */
    public bool $checked = false;

    public function __construct(
        public object $entity,
        public ?string $type,
        public ?Server $server,
        public string $serverName,
        public JsonApiRequestInterface $request,
    ) {
        $this->instances[] = $entity;
    }

    /**
     * Folds what a nested write recorded for the same entity into this entry.
     */
    public function absorb(self $later): void
    {
        $this->entity = $later->entity;
        $this->instances = [...$this->instances, ...$later->instances];
        $this->type ??= $later->type;
        $this->server ??= $later->server;
        $this->writtenBy = $later->writtenBy ?? $this->writtenBy;
        $this->namedBy ??= $later->namedBy;
        $this->lid ??= $later->lid;
        $this->primary = $this->primary || $later->primary;
        $this->deleted = $this->deleted || $later->deleted;
        $this->checked = $this->checked || $later->checked;
    }
}
