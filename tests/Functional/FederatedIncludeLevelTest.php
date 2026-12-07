<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\Federation\FederatedLeadsTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\Federation\RecordingOwnersTransport;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * One include level's reads to two owners go out together: `leads` relate to `campaigns`
 * from `crm` and `invoices` from `billing`, and the {@see RecordingOwnersTransport}
 * records when each read starts and completes.
 */
#[Group('federation')]
#[Group('spec:fetching-includes')]
final class FederatedIncludeLevelTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return FederatedLeadsTestKernel::class;
    }

    #[Test]
    public function oneLevelsReadsToTwoOwnersAreInFlightTogether(): void
    {
        $transport = $this->transport();

        $response = $this->handle('/leads?include=campaign,invoice');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, $transport->calls, 'both reads go to the transport in one call');
        self::assertSame([
            'start crm /campaigns?filter[id]=c1,c2',
            'start billing /invoices?filter[id]=i1,i2',
            'complete crm /campaigns?filter[id]=c1,c2',
            'complete billing /invoices?filter[id]=i1,i2',
        ], $transport->events);
        self::assertSame(['campaigns:c1', 'campaigns:c2', 'invoices:i1', 'invoices:i2'], $this->included($this->decode($response)));
    }

    #[Test]
    public function eachLevelBelowGoesOutTogetherToo(): void
    {
        $transport = $this->transport();

        // The second level reads each owner's targets of the other owner's resources.
        $response = $this->handle('/leads?include=campaign.invoice,invoice.campaign');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(2, $transport->calls, 'one transport call per level');
        self::assertSame([
            'start crm /campaigns?filter[id]=c1,c2',
            'start billing /invoices?filter[id]=i1,i2',
            'complete crm /campaigns?filter[id]=c1,c2',
            'complete billing /invoices?filter[id]=i1,i2',
            'start billing /invoices?filter[id]=for-c1,for-c2',
            'start crm /campaigns?filter[id]=for-i1,for-i2',
            'complete billing /invoices?filter[id]=for-c1,for-c2',
            'complete crm /campaigns?filter[id]=for-i1,for-i2',
        ], $transport->events);
        self::assertSame([
            'campaigns:c1', 'campaigns:c2', 'campaigns:for-i1', 'campaigns:for-i2',
            'invoices:for-c1', 'invoices:for-c2', 'invoices:i1', 'invoices:i2',
        ], $this->included($this->decode($response)));
    }

    #[Test]
    public function aLocalRelationsRemoteReadsGoOutWithTheRestOfTheirLevel(): void
    {
        $transport = $this->transport();

        // The agent is local; its invoices sit at the second level with the campaigns'.
        $response = $this->handle('/leads?include=agent.invoice,campaign.invoice');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(2, $transport->calls, 'one transport call per level');
        self::assertSame([
            'start crm /campaigns?filter[id]=c1,c2',
            'complete crm /campaigns?filter[id]=c1,c2',
            'start billing /invoices?filter[id]=for-c1,for-c2',
            'start billing /invoices?filter[id]=ia1,ia2',
            'complete billing /invoices?filter[id]=for-c1,for-c2',
            'complete billing /invoices?filter[id]=ia1,ia2',
        ], $transport->events);
        self::assertSame([
            'agents:a1', 'agents:a2', 'campaigns:c1', 'campaigns:c2',
            'invoices:for-c1', 'invoices:for-c2', 'invoices:ia1', 'invoices:ia2',
        ], $this->included($this->decode($response)));
    }

    #[Test]
    public function aLocalRelationsSubtreeWaitsForItsLevelsRemoteReads(): void
    {
        $transport = $this->transport();

        $response = $this->handle('/leads?include=agent.invoice,campaign');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([
            'start crm /campaigns?filter[id]=c1,c2',
            'complete crm /campaigns?filter[id]=c1,c2',
            'start billing /invoices?filter[id]=ia1,ia2',
            'complete billing /invoices?filter[id]=ia1,ia2',
        ], $transport->events, 'the first level\'s read goes out before the one below the local relation');
        self::assertSame(['agents:a1', 'agents:a2', 'campaigns:c1', 'campaigns:c2', 'invoices:ia1', 'invoices:ia2'], $this->included($this->decode($response)));
    }

    #[Test]
    public function aReadTwoRelationsQueueGoesOutOnce(): void
    {
        $transport = $this->transport();

        $response = $this->handle('/leads?include=campaign,sourceCampaign');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['start crm /campaigns?filter[id]=c1,c2', 'complete crm /campaigns?filter[id]=c1,c2'], $transport->events);
        self::assertSame(['campaigns:c1', 'campaigns:c2'], $this->included($this->decode($response)));
    }

    #[Test]
    public function aReadOutsideAnIncludeLevelGoesOutAtOnce(): void
    {
        $transport = $this->transport();

        $response = $this->handle('/leads/1/campaign');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, $transport->calls);
        self::assertSame(['start crm /campaigns?filter[id]=c1', 'complete crm /campaigns?filter[id]=c1'], $transport->events);
    }

    private function transport(): RecordingOwnersTransport
    {
        $transport = static::getContainer()->get(RecordingOwnersTransport::class);
        self::assertInstanceOf(RecordingOwnersTransport::class, $transport);
        $transport->reset();

        return $transport;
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
