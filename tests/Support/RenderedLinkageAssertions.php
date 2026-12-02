<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Support;

use haddowg\JsonApi\OpenApi\GeneratorContract;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;

/**
 * Checks a server's documents against what its OpenAPI document promises: every
 * relationship object whose component lists `data` in `required` carries `data` wherever a
 * response renders it, on primary and included resources alike. The Symfony bundle's suites
 * run the same checks.
 *
 * @phpstan-require-extends \Orchestra\Testbench\TestCase
 */
trait RenderedLinkageAssertions
{
    /**
     * The relations whose relationship object requires `data`, keyed by type, read off the
     * projected document of the default server.
     *
     * @return array<string, list<string>>
     */
    protected function requiredLinkage(): array
    {
        $factory = $this->app?->make(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $document = \json_decode((string) \json_encode($factory->forServer()->toArray()), true);
        $schemas = self::linkageDig($document, 'components', 'schemas');
        self::assertIsArray($schemas);

        $required = [];
        foreach ($schemas as $schema) {
            $type = self::linkageDig($schema, 'properties', 'type', 'const');
            $relationships = self::linkageDig($schema, 'properties', 'relationships', 'properties');
            if (!\is_string($type) || !\is_array($relationships)) {
                continue;
            }
            foreach ($relationships as $name => $reference) {
                $ref = self::linkageDig($reference, '$ref');
                $component = \is_string($ref) ? ($schemas[\substr($ref, \strlen('#/components/schemas/'))] ?? null) : null;
                if (\is_array($component) && \in_array('data', (array) ($component['required'] ?? []), true)) {
                    $required[$type][] = (string) $name;
                }
            }
        }
        \ksort($required);

        return $required;
    }

    /**
     * Asserts every relationship `$document` renders on a resource of a type in `$required`
     * carries `data` when its component requires it.
     *
     * @param array<string, list<string>> $required
     */
    protected function assertRequiredLinkageRenders(array $required, mixed $document, string $context): void
    {
        self::assertIsArray($document);
        $data = $document['data'] ?? null;
        $resources = \is_array($data) && \array_is_list($data) ? $data : [$data];
        $included = $document['included'] ?? [];
        foreach ([...$resources, ...(\is_array($included) ? $included : [])] as $resource) {
            if (!\is_array($resource) || !\is_string($resource['type'] ?? null)) {
                continue;
            }
            $relationships = \is_array($resource['relationships'] ?? null) ? $resource['relationships'] : [];
            foreach ($required[$resource['type']] ?? [] as $name) {
                if (!\array_key_exists($name, $relationships)) {
                    continue;
                }
                $relationship = $relationships[$name];
                self::assertIsArray($relationship);
                self::assertArrayHasKey('data', $relationship, \sprintf('%s: %s %s "%s"', $context, $resource['type'], \is_scalar($resource['id'] ?? null) ? (string) $resource['id'] : '?', $name));
            }
        }
    }

    /**
     * The contract tier the document's required linkage declares: `RENDERED_LINKAGE` when
     * some relationship object requires `data`, else the baseline.
     */
    protected function linkageTier(): int
    {
        return $this->requiredLinkage() === [] ? GeneratorContract::BASELINE : GeneratorContract::RENDERED_LINKAGE;
    }

    private static function linkageDig(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = \is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }
}
