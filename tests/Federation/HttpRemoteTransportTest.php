<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Federation;

use haddowg\JsonApi\Exception\AuthenticationRequired;
use haddowg\JsonApi\Exception\RemoteContractMismatch;
use haddowg\JsonApi\Exception\RemoteUnavailable;
use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApiBundle\Federation\HttpRemoteTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(HttpRemoteTransport::class)]
final class HttpRemoteTransportTest extends TestCase
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $started = [];

    /** @var list<string> */
    private array $events = [];

    #[Test]
    public function aReadIsAGetUnderTheOwnersBaseUriWithTheForwardedHeaders(): void
    {
        $transport = $this->transport([new MockResponse('{"data":[{"type":"contacts","id":"c1"}]}')]);

        [$document] = $transport->send([RemoteRequest::collection(self::contacts(), ['id' => ['c1']], context: FederationContext::of(['Authorization' => 'Bearer caller', 'traceparent' => '00-a-b-01']))]);

        self::assertSame(200, $document->status);
        self::assertSame('c1', $document->resources()[0]->id());
        self::assertSame('GET', $this->started[0]['method']);
        self::assertSame('https://crm.internal/api/contacts?filter%5Bid%5D=c1', $this->started[0]['url']);
        $headers = \is_array($this->started[0]['options']['normalized_headers'] ?? null) ? $this->started[0]['options']['normalized_headers'] : [];
        self::assertSame(['Authorization: Bearer caller'], $headers['authorization'] ?? null);
        self::assertSame(['traceparent: 00-a-b-01'], $headers['traceparent'] ?? null);
        self::assertSame(['Accept: application/vnd.api+json'], $headers['accept'] ?? null);
    }

    #[Test]
    public function eachOwnerHasItsOwnTimeouts(): void
    {
        $transport = $this->transport([new MockResponse('{"data":[]}'), new MockResponse('{"data":[]}')]);

        $transport->send([
            new RemoteRequest('crm', '/contacts'),
            new RemoteRequest('erp', '/invoices'),
        ]);

        self::assertSame(2.5, $this->started[0]['options']['timeout'] ?? null);
        self::assertSame(10.0, $this->started[0]['options']['max_duration'] ?? null);
        self::assertSame('https://erp.internal/invoices', $this->started[1]['url']);
        self::assertNotSame(2.5, $this->started[1]['options']['timeout'] ?? null, 'erp keeps the client default');
    }

    #[Test]
    public function aFailedOwnerFailsClosed(): void
    {
        $transport = $this->transport([
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['error' => 'Idle timeout reached']),
            new MockResponse('{"errors":[{"status":"401"}]}', ['http_code' => 401]),
            new MockResponse('{"errors":[{"status":"400","code":"FILTERING_UNRECOGNIZED"}]}', ['http_code' => 400]),
        ]);

        $documents = $transport->send(\array_fill(0, 4, new RemoteRequest('crm', '/contacts', includePath: 'contacts')));

        self::assertSame([503, 0, 401, 400], \array_map(static fn($document): int => $document->status, $documents));
        foreach ([RemoteUnavailable::class, RemoteUnavailable::class, AuthenticationRequired::class, RemoteContractMismatch::class] as $index => $failure) {
            try {
                $documents[$index]->orFail();
                self::fail('The read failed.');
            } catch (\Exception $exception) {
                self::assertInstanceOf($failure, $exception);
            }
        }
    }

    #[Test]
    public function everyReadOfOneSendStartsBeforeAnyAnswerIsRead(): void
    {
        $body = function (string $name): \Generator {
            $this->events[] = 'read ' . $name;
            yield '{"data":[]}';
        };
        $transport = $this->transport([new MockResponse($body('a')), new MockResponse($body('b')), new MockResponse($body('c'))]);

        $transport->send([new RemoteRequest('crm', '/a'), new RemoteRequest('crm', '/b'), new RemoteRequest('erp', '/c')]);

        self::assertSame(['start /api/a', 'start /api/b', 'start /c'], \array_slice($this->events, 0, 3));
        self::assertCount(6, $this->events);
    }

    #[Test]
    public function aStartedReadIsTakenBySendInsteadOfSentAgain(): void
    {
        $transport = $this->transport([new MockResponse('{"data":[{"type":"contacts","id":"c1"}]}')]);
        $read = new RemoteRequest('crm', '/contacts', ['filter[id]' => 'c1']);

        $transport->start([$read]);
        $transport->start([new RemoteRequest('crm', '/contacts', ['filter[id]' => 'c1'])]);
        self::assertCount(1, $this->started, 'an equal read already started is not started twice');

        [$document] = $transport->send([$read]);

        self::assertCount(1, $this->started);
        self::assertSame(200, $document->status);
        self::assertSame('c1', $document->resources()[0]->id());
    }

    #[Test]
    public function aReadThatFinishesWhileProgressingIsAnsweredBySend(): void
    {
        $transport = $this->transport([
            new MockResponse('{"data":[{"type":"contacts","id":"c1"}]}'),
            new MockResponse('{"errors":[{"status":"404"}]}', ['http_code' => 404]),
            new MockResponse('', ['error' => 'Connection refused']),
        ]);
        $reads = [new RemoteRequest('crm', '/a'), new RemoteRequest('crm', '/b'), new RemoteRequest('crm', '/c')];

        $transport->start($reads);
        $transport->progress();
        $documents = $transport->send($reads);

        self::assertSame([200, 404, 0], \array_map(static fn($document): int => $document->status, $documents));
        self::assertSame('c1', $documents[0]->resources()[0]->id());
    }

    #[Test]
    public function aStartedReadLeavesMaxDurationToSend(): void
    {
        $transport = $this->transport([new MockResponse('{"data":[]}')]);

        $transport->start([new RemoteRequest('crm', '/contacts')]);

        self::assertSame(2.5, $this->started[0]['options']['timeout'] ?? null);
        self::assertNotSame(10.0, $this->started[0]['options']['max_duration'] ?? null, 'the client would count it from the start');
    }

    #[Test]
    public function resetDropsTheReadsNoSendTook(): void
    {
        $transport = $this->transport([new MockResponse('{"data":[]}'), new MockResponse('{"data":[]}')]);
        $read = new RemoteRequest('crm', '/contacts');

        $transport->start([$read]);
        $transport->reset();
        [$document] = $transport->send([$read]);

        self::assertCount(2, $this->started, 'send starts the read again');
        self::assertSame(200, $document->status);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function transport(array $responses): HttpRemoteTransport
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->started[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $this->events[] = 'start ' . (\parse_url($url, \PHP_URL_PATH) ?: '');

            return \array_shift($responses) ?? new MockResponse('', ['http_code' => 500]);
        });

        return new HttpRemoteTransport([
            'crm' => ['base_uri' => 'https://crm.internal/api/', 'timeout' => 2.5, 'max_duration' => 10.0],
            'erp' => ['base_uri' => 'https://erp.internal'],
        ], $client);
    }

    private static function contacts(): RemoteTypeDescriptor
    {
        return new RemoteTypeDescriptor('contacts', 'crm', idFilter: 'id', listFilters: ['id']);
    }
}
