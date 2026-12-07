<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Federation\Sockets;

use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApiBundle\Federation\HttpRemoteTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The HTTP transport over real sockets, against `php -S` owners that sleep before they
 * answer. Each owner takes 400ms, and the timings leave 200ms for everything else.
 */
#[CoversClass(HttpRemoteTransport::class)]
#[Group('sockets')]
final class HttpRemoteTransportSocketTest extends TestCase
{
    private const int DELAY_MS = 400;

    private static ?OwnerServer $crm = null;

    private static ?OwnerServer $billing = null;

    public static function setUpBeforeClass(): void
    {
        self::$crm = new OwnerServer(self::DELAY_MS);
        self::$billing = new OwnerServer(self::DELAY_MS);
    }

    public static function tearDownAfterClass(): void
    {
        self::$crm?->stop();
        self::$billing?->stop();
        self::$crm = self::$billing = null;
    }

    #[Test]
    public function twoOwnersOfOneSendTakeAsLongAsTheSlowerOne(): void
    {
        $transport = $this->transport();

        $started = \microtime(true);
        $documents = $transport->send([self::campaign('c1'), self::invoice('i1')]);
        $elapsed = \microtime(true) - $started;

        self::assertSame([200, 200], [$documents[0]->status, $documents[1]->status]);
        self::assertSame('c1', $documents[0]->resources()[0]->id());
        self::assertSame('i1', $documents[1]->resources()[0]->id());
        self::assertLessThan(0.6, $elapsed, \sprintf('%.3fs: the owners answered one after the other', $elapsed));
    }

    #[Test]
    public function aStartedReadIsInFlightWhileTheCallerWorks(): void
    {
        $transport = $this->transport();

        $started = \microtime(true);
        $transport->start([self::campaign('c1')]);
        $transport->progress();
        \usleep(1000 * self::DELAY_MS); // the caller's own work
        $transport->progress();
        [$document] = $transport->send([self::campaign('c1')]);
        $elapsed = \microtime(true) - $started;

        self::assertSame(200, $document->status);
        self::assertSame('c1', $document->resources()[0]->id());
        self::assertLessThan(0.6, $elapsed, \sprintf('%.3fs: the read waited for the caller\'s work', $elapsed));
    }

    #[Test]
    public function aStartedReadsMaxDurationCountsFromWhenSendWaits(): void
    {
        // The owner answers within max_duration of the start, but the caller's work runs past it.
        $transport = $this->transport(maxDuration: 0.3, delayMs: 100);

        $transport->start([self::campaign('c1', 100)]);
        \usleep(500_000);
        [$document] = $transport->send([self::campaign('c1', 100)]);

        self::assertSame(200, $document->status);
    }

    #[Test]
    public function aStartedReadStillTimesOutOnceSendWaits(): void
    {
        $transport = $this->transport(maxDuration: 0.3);

        $transport->start([self::campaign('c1', 1500)]);
        \usleep(200_000);
        $started = \microtime(true);
        [$document] = $transport->send([self::campaign('c1', 1500)]);
        $elapsed = \microtime(true) - $started;

        self::assertSame(0, $document->status, 'an owner that runs past max_duration answers as unavailable');
        self::assertGreaterThanOrEqual(0.29, $elapsed);
        self::assertLessThan(0.6, $elapsed, 'the wait stops at max_duration');
    }

    #[Test]
    public function aStartedReadsIdleTimeoutCountsFromWhenSendWaits(): void
    {
        $transport = $this->transport(timeout: 0.3);

        $transport->start([self::campaign('c1', 1500)]);
        $started = \microtime(true);
        [$document] = $transport->send([self::campaign('c1', 1500)]);
        $elapsed = \microtime(true) - $started;

        self::assertSame(0, $document->status, 'an owner that sends nothing for longer than timeout answers as unavailable');
        self::assertLessThan(0.6, $elapsed);
    }

    private function transport(?float $timeout = null, ?float $maxDuration = null, ?int $delayMs = null): HttpRemoteTransport
    {
        \assert(self::$crm !== null && self::$billing !== null);

        return new HttpRemoteTransport([
            'crm' => ['base_uri' => self::$crm->baseUri, 'timeout' => $timeout, 'max_duration' => $maxDuration],
            'billing' => ['base_uri' => self::$billing->baseUri],
        ], HttpClient::create());
    }

    private static function campaign(string $id, ?int $delayMs = null): RemoteRequest
    {
        return new RemoteRequest('crm', '/campaigns', ['filter[id]' => $id, ...($delayMs !== null ? ['delay' => (string) $delayMs] : [])]);
    }

    private static function invoice(string $id): RemoteRequest
    {
        return new RemoteRequest('billing', '/invoices', ['filter[id]' => $id]);
    }
}
