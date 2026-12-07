<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Federation\Sockets\OwnerServer;
use haddowg\JsonApiBundle\Tests\Functional\App\Federation\FederatedLeadsTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\Federation\SlowLocalWork;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The leads of {@see FederatedLeadsTestKernel} read from `php -S` owners over real
 * sockets, each owner taking 400ms to answer. The timings leave 200ms for everything else.
 */
#[Group('federation')]
#[Group('sockets')]
final class FederatedHttpOwnersTest extends JsonApiFunctionalTestCase
{
    private const int DELAY_MS = 400;

    private static ?OwnerServer $crm = null;

    private static ?OwnerServer $billing = null;

    protected static function getKernelClass(): string
    {
        return FederatedLeadsTestKernel::class;
    }

    public static function setUpBeforeClass(): void
    {
        self::$crm = new OwnerServer(self::DELAY_MS);
        self::$billing = new OwnerServer(self::DELAY_MS);
        foreach (['OWNER_CRM_URI' => self::$crm->baseUri, 'OWNER_BILLING_URI' => self::$billing->baseUri] as $name => $uri) {
            $_SERVER[$name] = $_ENV[$name] = $uri;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$crm?->stop();
        self::$billing?->stop();
        self::$crm = self::$billing = null;
        unset($_SERVER['OWNER_CRM_URI'], $_ENV['OWNER_CRM_URI'], $_SERVER['OWNER_BILLING_URI'], $_ENV['OWNER_BILLING_URI']);
    }

    protected function afterBoot(): void
    {
        static::ensureKernelShutdown();
        static::bootKernel(['environment' => 'http', 'debug' => false]);
        SlowLocalWork::$nextMs = 0;

        // Warm the container and the client before anything is timed.
        $this->handle('/leads');
    }

    #[Test]
    public function oneLevelsReadsToTwoOwnersTakeAsLongAsTheSlowerOwner(): void
    {
        [$response, $elapsed] = $this->timed('/leads?include=campaign,invoice');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['campaigns:c1', 'campaigns:c2', 'invoices:i1', 'invoices:i2'], $this->included($this->decode($response)));
        self::assertLessThan(0.6, $elapsed, \sprintf('%.3fs: the owners answered one after the other', $elapsed));
    }

    #[Test]
    public function aRemoteReadIsInFlightWhileTheLevelsLocalWorkRuns(): void
    {
        // The agents load after the campaigns' read starts, and take as long as the owner.
        SlowLocalWork::$nextMs = self::DELAY_MS;

        [$response, $elapsed] = $this->timed('/leads?include=campaign,agent');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(0, SlowLocalWork::$nextMs, 'the local work ran');
        self::assertSame(['agents:a1', 'agents:a2', 'campaigns:c1', 'campaigns:c2'], $this->included($this->decode($response)));
        self::assertLessThan(0.6, $elapsed, \sprintf('%.3fs: the read waited for the local work', $elapsed));
    }

    /**
     * @return array{\Symfony\Component\HttpFoundation\Response, float}
     */
    private function timed(string $path): array
    {
        $started = \microtime(true);
        $response = $this->handle($path);

        return [$response, \microtime(true) - $started];
    }

    /**
     * The `type:id` of every included resource, sorted.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function included(array $document): array
    {
        $keys = [];
        foreach (\is_array($document['included'] ?? null) ? $document['included'] : [] as $resource) {
            if (\is_array($resource) && \is_string($resource['type'] ?? null) && \is_string($resource['id'] ?? null)) {
                $keys[] = $resource['type'] . ':' . $resource['id'];
            }
        }
        \sort($keys);

        return $keys;
    }
}
