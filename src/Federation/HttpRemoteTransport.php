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
 * started before any response is read, so the client runs them concurrently.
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
        $responses = [];
        foreach ($requests as $index => $request) {
            try {
                $responses[$index] = $this->start($request);
            } catch (TransportExceptionInterface) {
                $responses[$index] = null;
            }
        }

        $documents = [];
        foreach ($requests as $index => $request) {
            $documents[] = self::read($request, $responses[$index] ?? null);
        }

        return $documents;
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

    private static function read(RemoteRequest $request, ?ResponseInterface $response): RemoteDocument
    {
        if ($response === null) {
            return new RemoteDocument($request, 0);
        }

        try {
            return RemoteDocument::fromJson($request, $response->getStatusCode(), $response->getContent(false));
        } catch (TransportExceptionInterface) {
            return new RemoteDocument($request, 0);
        }
    }
}
