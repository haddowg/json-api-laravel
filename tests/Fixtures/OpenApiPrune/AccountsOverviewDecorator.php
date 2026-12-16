<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\OpenApiPrune;

use haddowg\JsonApi\OpenApi\OpenApi;
use haddowg\JsonApi\OpenApi\Operation;
use haddowg\JsonApi\OpenApi\PathItem;
use haddowg\JsonApi\OpenApi\Response;
use haddowg\JsonApi\OpenApi\Responses;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApiLaravel\OpenApi\OpenApiFactoryInterface;

/**
 * Adds a hand-written `GET /accounts-overview` answering with the generated
 * `AccountsCollection`, which no generated operation uses, and a `Glossary` schema nothing
 * references.
 *
 * @internal
 */
final class AccountsOverviewDecorator implements OpenApiFactoryInterface
{
    public function decorate(OpenApi $document, string $server): OpenApi
    {
        $operation = new Operation((new Responses())->with('200', Response::ofSchema('Every account.', Schema::ref('#/components/schemas/AccountsCollection'))));

        return $document
            ->withPath('/accounts-overview', new PathItem(['get' => $operation]))
            ->withComponents($document->components->withSchema('Glossary', Schema::ofType('string')));
    }
}
