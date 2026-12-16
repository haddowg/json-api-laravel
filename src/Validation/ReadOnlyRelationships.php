<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Validation;

use haddowg\JsonApi\Exception\RelationshipWriteProhibited;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\RejectsReadOnlyRelationshipsInterface;

/**
 * Refuses a create or update body that sends a relationship the client cannot write in this
 * request, when the server rejects read-only relationships. Core makes the same check while
 * hydrating, but the write paths strip the body's relationships before core sees them, so
 * this is the check that runs. It goes before validation and before the relation's replace
 * and remove guards, so the `403` wins over a `422` and over `FULL_REPLACEMENT_PROHIBITED`
 * for the same body.
 *
 * @internal
 */
final class ReadOnlyRelationships
{
    /**
     * @throws RelationshipWriteProhibited
     */
    public static function reject(RejectsReadOnlyRelationshipsInterface $server, AbstractResource $resource, JsonApiRequestInterface $request, bool $creating): void
    {
        if (!$server->rejectsReadOnlyRelationships()) {
            return;
        }

        $data = $request->getResource();
        $relationships = \is_array($data) ? ($data['relationships'] ?? null) : null;
        if (!\is_array($relationships)) {
            return;
        }

        $prohibited = [];
        foreach ($resource->allFields() as $field) {
            if (!$field instanceof RelationInterface || $field->isHidden()) {
                continue;
            }
            if (\array_key_exists($field->name(), $relationships) && $field->isReadOnlyFor($creating, $request)) {
                $prohibited[] = $field->name();
            }
        }

        if ($prohibited !== []) {
            throw new RelationshipWriteProhibited($prohibited);
        }
    }
}
