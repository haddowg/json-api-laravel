<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataPersister\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * The relations a write set, by the model that holds them.
 *
 * The persister unsets a relation once it is stored, so the next read takes it from
 * storage. That leaves nothing on the model to show the write set it, and the load state
 * would report it unloaded. The response to the write renders the linkage it set, so the
 * persister notes it here and {@see \haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentRelationshipLoadState}
 * reads the note. {@see \haddowg\JsonApiLaravel\Operation\RelationFillHook} notes a computed
 * relation its hook wrote for the same reason. A note lasts as long as its model does.
 *
 * @internal
 */
final class WrittenRelations
{
    /**
     * @var \WeakMap<Model, array<string, true>>|null
     */
    private static ?\WeakMap $written = null;

    public static function mark(Model $model, string $method): void
    {
        self::$written ??= new \WeakMap();
        $methods = self::$written[$model] ?? [];
        $methods[$method] = true;
        self::$written[$model] = $methods;
    }

    public static function has(Model $model, string $method): bool
    {
        return isset(self::$written[$model][$method]);
    }
}
