<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteDescription;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Schema\Link\ResourceLinks;
use haddowg\JsonApi\Serializer\AbstractSerializer;
use haddowg\JsonApi\Serializer\SelfLinkAwareInterface;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiSerializer;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * A standalone serializer that opts out of its `self` link.
 *
 * @internal
 */
#[AsJsonApiSerializer(type: 'shelfmarks', operations: [Operation::FetchOne])]
final class ShelfmarkSerializer extends AbstractSerializer implements SelfLinkAwareInterface
{
    public function emitsSelfLink(): bool
    {
        return false;
    }

    public function getType(mixed $object): string
    {
        return 'shelfmarks';
    }

    public function getId(mixed $object): string
    {
        return $object instanceof Volume ? $object->id : '';
    }

    public function getMeta(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }

    public function getLinks(mixed $object, JsonApiRequestInterface $request): ?ResourceLinks
    {
        return null;
    }

    public function getAttributes(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }

    public function getDefaultIncludedRelationships(mixed $object): array
    {
        return [];
    }

    public function getRelationships(mixed $object, JsonApiRequestInterface $request): array
    {
        return [];
    }
}
