<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTransportInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends reads to remote types' owners over HTTP with `symfony/http-client`. Each owner
 * name maps to a base URI and its own timeouts. Every request of one {@see send()} is
 * started before any response is read, and the responses are streamed together, so the
 * client runs them concurrently and reads each as it completes.
 *
 * A timeout or a failed connection answers status `0`; an owner's error status is
 * answered as it is, for {@see RemoteDocument::orFail()} to map.
 */
final class HttpRemoteTransport implements RemoteTransportInterface
{
    private readonly HttpClientInterface $client;

    /**
     * @param array<string, array{base_uri: string, timeout?: float|null, max_duration?: float|null}> $owners owner name => its base URI and timeouts in seconds
     * @param HttpClientInterface|null                                                                $client the application's client, else a default one
     */
    public function __construct(
        private readonly array $owners,
        ?HttpClientInterface $client = null,
    ) {
        $this->client = $client ?? HttpClient::create();
    }

    public function send(array $requests): array
    {
        $documents = [];
        $responses = [];
        /** @var \SplObjectStorage<ResponseInterface, int> $indices */
        $indices = new \SplObjectStorage();
        foreach ($requests as $index => $request) {
            try {
                $response = $this->start($request);
                $responses[] = $response;
                $indices[$response] = $index;
            } catch (TransportExceptionInterface) {
                $documents[$index] = new RemoteDocument($request, 0);
            }
        }

        if ($responses !== []) {
            foreach ($this->client->stream($responses) as $response => $chunk) {
                $index = $indices[$response];
                if (isset($documents[$index])) {
                    continue;
                }
                try {
                    // The chunk first, so a failed one throws here; then the status, which
                    // keeps the client from throwing for an owner's error status.
                    $last = $chunk->isLast();
                    $status = $response->getStatusCode();
                    if ($last) {
                        $documents[$index] = RemoteDocument::fromJson($requests[$index], $status, $response->getContent(false));
                    }
                } catch (TransportExceptionInterface) {
                    $response->cancel();
                    $documents[$index] = new RemoteDocument($requests[$index], 0);
                }
            }
        }

        $answered = [];
        foreach ($requests as $index => $request) {
            $answered[] = $documents[$index] ?? new RemoteDocument($request, 0);
        }

        return $answered;
    }

    private function start(RemoteRequest $request): ResponseInterface
    {
        $owner = $this->owners[$request->owner] ?? throw new \LogicException(\sprintf(
            'No base URI is configured for the owner "%s". Add it under json_api.federation.owners.',
            $request->owner,
        ));

        $options = ['headers' => ['Accept' => 'application/vnd.api+json', ...$request->headers]];
        if (($owner['timeout'] ?? null) !== null) {
            $options['timeout'] = $owner['timeout'];
        }
        if (($owner['max_duration'] ?? null) !== null) {
            $options['max_duration'] = $owner['max_duration'];
        }

        return $this->client->request('GET', \rtrim($owner['base_uri'], '/') . $request->uri(), $options);
    }
}
