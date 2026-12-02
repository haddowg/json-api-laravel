<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\RenderedLinkage;

/**
 * @internal
 */
final class InMemoryRenderedLinkageTest extends RenderedLinkageTestCase
{
    protected function store(): string
    {
        return 'memory';
    }
}
