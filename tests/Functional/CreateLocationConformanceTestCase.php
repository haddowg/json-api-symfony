<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * A create answers `201` with a `Location` only when the type serves the fetch-one route
 * the header names.
 */
abstract class CreateLocationConformanceTestCase extends JsonApiFunctionalTestCase
{
    #[Test]
    #[Group('spec:crud')]
    public function aTypeServingFetchOneSendsTheLocationOfTheCreatedResource(): void
    {
        $response = $this->create('cl-notes', 'n1');

        self::assertSame('https://example.test/cl-notes/n1', $response->headers->get('Location'));
        self::assertSame(200, $this->handle('/cl-notes/n1')->getStatusCode());
    }

    #[Test]
    #[Group('spec:crud')]
    public function aCreateOnlyTypeSendsNoLocation(): void
    {
        $response = $this->create('cl-signals', 's1');

        self::assertFalse($response->headers->has('Location'));
        $router = static::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertNotNull($router->getRouteCollection()->get('jsonapi.cl-signals.create'));
        self::assertNull($router->getRouteCollection()->get('jsonapi.cl-signals.show'));
    }

    #[Test]
    #[Group('spec:crud')]
    public function aTypeRenderingNoSelfLinkStillSendsTheLocationItServes(): void
    {
        $response = $this->create('cl-beacons', 'b1');

        self::assertSame('https://example.test/cl-beacons/b1', $response->headers->get('Location'));
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);
        self::assertArrayNotHasKey('self', (array) ($data['links'] ?? []));
        self::assertSame(200, $this->handle('/cl-beacons/b1')->getStatusCode());
    }

    #[Test]
    public function theBrowserRequiresALocationOnlyWhereOneIsSent(): void
    {
        foreach (['cl-notes' => true, 'cl-signals' => false, 'cl-beacons' => true] as $type => $sent) {
            $browser = $this->browser();
            $browser->post('/' . $type, ['data' => ['type' => $type, 'id' => 'x1', 'attributes' => ['name' => 'X']]])->assertCreated();

            self::assertSame($sent, $browser->getResponse()->headers->has('Location'), $type);
        }
    }

    #[Test]
    #[Group('spec:document-resource-objects')]
    public function aCreatedResourceOfACreateOnlyTypeRendersNoSelfLink(): void
    {
        self::assertNull($this->selfOf($this->decode($this->create('cl-signals', 's1'))['data'] ?? null));
        self::assertSame(['href' => 'https://example.test/cl-notes/n1'], $this->selfOf($this->decode($this->create('cl-notes', 'n1'))['data'] ?? null));
    }

    #[Test]
    #[Group('spec:document-resource-objects')]
    public function theMembersOfACollectionOnlyTypeRenderNoSelfLinkAndKeepTheirRelationshipLinks(): void
    {
        $response = $this->handle('/cl-logs');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $document = $this->decode($response);
        $members = $document['data'] ?? null;
        self::assertIsArray($members);
        self::assertCount(1, $members);

        self::assertNull($this->selfOf($members[0]));
        self::assertSame([
            'self' => ['href' => 'https://example.test/cl-logs/l1/relationships/note'],
            'related' => ['href' => 'https://example.test/cl-logs/l1/note'],
        ], $this->relationshipLinks($members[0], 'note'));
        // The document's own self is the request URI.
        self::assertIsArray($document['links'] ?? null);
        self::assertArrayHasKey('self', $document['links']);
    }

    #[Test]
    #[Group('spec:document-compound-documents')]
    public function anIncludedResourceOfACollectionOnlyTypeRendersNoSelfLink(): void
    {
        $response = $this->handle('/cl-notes/n0?include=logs');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $document = $this->decode($response);

        self::assertSame(['href' => 'https://example.test/cl-notes/n0'], $this->selfOf($document['data'] ?? null));
        $links = $this->relationshipLinks($document['data'] ?? null, 'logs');
        self::assertIsArray($links);
        self::assertSame(['href' => 'https://example.test/cl-notes/n0/relationships/logs'], $links['self'] ?? null);
        self::assertSame(['href' => 'https://example.test/cl-notes/n0/logs'], $links['related'] ?? null);

        $included = $document['included'] ?? null;
        self::assertIsArray($included);
        self::assertCount(1, $included);
        self::assertIsArray($included[0]);
        self::assertSame('cl-logs', $included[0]['type'] ?? null);
        self::assertNull($this->selfOf($included[0]));
    }

    #[Test]
    #[Group('spec:ext-atomic')]
    public function anAtomicResultOfACreateOnlyTypeRendersNoSelfLink(): void
    {
        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        $kernel = static::$kernel;
        self::assertNotNull($kernel);
        $response = $kernel->handle(Request::create('/operations', 'POST', server: ['CONTENT_TYPE' => $ext, 'HTTP_ACCEPT' => $ext], content: \json_encode(['atomic:operations' => [
            ['op' => 'add', 'data' => ['type' => 'cl-signals', 'id' => 's9', 'attributes' => ['name' => 'Batch']]],
            ['op' => 'add', 'data' => ['type' => 'cl-notes', 'id' => 'n9', 'attributes' => ['name' => 'Batch']]],
        ]], \JSON_THROW_ON_ERROR)), HttpKernelInterface::MAIN_REQUEST, true);
        $this->restoreHandlers();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $results = $this->decode($response)['atomic:results'] ?? null;
        self::assertIsArray($results);
        self::assertCount(2, $results);
        self::assertIsArray($results[0]);
        self::assertIsArray($results[1]);
        self::assertNull($this->selfOf($results[0]['data'] ?? null));
        self::assertSame(['href' => 'https://example.test/cl-notes/n9'], $this->selfOf($results[1]['data'] ?? null));
    }

    private function selfOf(mixed $resource): mixed
    {
        self::assertIsArray($resource);
        $links = $resource['links'] ?? [];
        self::assertIsArray($links);

        return $links['self'] ?? null;
    }

    private function relationshipLinks(mixed $resource, string $relation): mixed
    {
        self::assertIsArray($resource);
        $relationships = $resource['relationships'] ?? null;
        self::assertIsArray($relationships);
        $relationship = $relationships[$relation] ?? null;
        self::assertIsArray($relationship);

        return $relationship['links'] ?? null;
    }

    private function create(string $type, string $id): Response
    {
        $response = $this->handle('/' . $type, 'POST', ['data' => ['type' => $type, 'id' => $id, 'attributes' => ['name' => 'First']]]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $response;
    }
}
