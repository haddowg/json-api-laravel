<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\StaticAnalysis;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiLaravel\DataProvider\AbstractDataProvider;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\ProjectsLinkageInterface;
use haddowg\JsonApiLaravel\DataProvider\TranslatesStoredKeysInterface;

/**
 * Never executed. An application's own provider for a type whose rows keep an integer
 * primary key and render a code, implementing the stored-key translation and the linkage
 * projection, analysed by phpstan-hooks.neon.
 *
 * @extends AbstractDataProvider<HookAlbum>
 */
final class AlternateKeyProviderTypes extends AbstractDataProvider implements TranslatesStoredKeysInterface, ProjectsLinkageInterface
{
    /**
     * @param array<int, string> $codes each row's code, by primary key
     */
    public function __construct(private readonly array $codes) {}

    public function supports(string $type): bool
    {
        return $type === 'hookAlbums';
    }

    public function fetchOne(string $type, string $id): ?object
    {
        return null;
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        return new CollectionResult([]);
    }

    public function translatesStoredKeys(string $type): bool
    {
        return $type === 'hookAlbums';
    }

    public function wireIdsOfStoredKeys(string $type, array $keys): array
    {
        $wireIds = [];
        foreach ($keys as $key) {
            $code = $this->codes[(int) $key] ?? null;
            if ($code !== null) {
                $wireIds[(string) $key] = $code;
            }
        }

        return $wireIds;
    }

    public function storedKeysOfWireIds(string $type, array $wireIds): array
    {
        $keys = [];
        foreach ($wireIds as $wireId) {
            $key = \array_search($wireId, $this->codes, true);
            if ($key !== false) {
                $keys[$wireId] = $key;
            }
        }

        return $keys;
    }

    public function projectToOneLinkage(string $parentType, array $parents, RelationInterface $relation, string $relatedType, JsonApiRequestInterface $request): array
    {
        $linkage = [];
        foreach ($parents as $parent) {
            $key = $parent instanceof HookAlbum ? $parent->getAttribute('parent_id') : null;
            $linkage[\spl_object_id($parent)] = \is_int($key) ? $this->codes[$key] ?? null : null;
        }

        return $linkage;
    }
}
