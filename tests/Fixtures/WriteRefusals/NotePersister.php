<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteRefusals;

use haddowg\JsonApiLaravel\DataPersister\AbstractDataPersister;

/**
 * A persister of the application's own for `notes` that says nothing about the write
 * refusals it can raise.
 *
 * @internal
 */
class NotePersister extends AbstractDataPersister
{
    public function supports(string $type): bool
    {
        return $type === 'notes';
    }

    public function instantiate(string $type): object
    {
        return new Note();
    }

    public function create(string $type, object $entity): object
    {
        return $entity;
    }

    public function update(string $type, object $entity): object
    {
        return $entity;
    }

    public function delete(string $type, object $entity): void {}
}
