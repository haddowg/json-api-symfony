<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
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

    private function create(string $type, string $id): Response
    {
        $response = $this->handle('/' . $type, 'POST', ['data' => ['type' => $type, 'id' => $id, 'attributes' => ['name' => 'First']]]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $response;
    }
}
