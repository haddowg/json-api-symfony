<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\OpenApi;

use haddowg\JsonApi\OpenApi\OpenApi;
use haddowg\JsonApi\OpenApi\Operation;
use haddowg\JsonApi\OpenApi\PathItem;
use haddowg\JsonApi\OpenApi\Response;
use haddowg\JsonApi\OpenApi\Responses;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApiBundle\OpenApi\OpenApiFactoryInterface;

/**
 * Adds a hand-written `GET /shelves-overview` answering with the generated
 * `ShelvesCollection`, which no generated operation uses, and a `Glossary` schema nothing
 * references.
 */
final class ShelvesOverviewDecorator implements OpenApiFactoryInterface
{
    public function decorate(OpenApi $document, string $server): OpenApi
    {
        $operation = new Operation((new Responses())->with('200', Response::ofSchema('Every shelf.', Schema::ref('#/components/schemas/ShelvesCollection'))));

        return $document
            ->withPath('/shelves-overview', new PathItem(['get' => $operation]))
            ->withComponents($document->components->withSchema('Glossary', Schema::ofType('string')));
    }
}
