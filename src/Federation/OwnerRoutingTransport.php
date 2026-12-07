<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTransportInterface;

/**
 * Hands each read to the transport its owner is configured with, an HTTP one or an
 * in-process one, and answers in the order the reads came in. The reads for one
 * transport go to it in one call, so the HTTP transport still sends them together.
 *
 * A read {@see start()} starts goes to its transport early when that transport
 * {@see StartsRemoteReadsInterface starts reads}; any other transport gets it at {@see send()}.
 */
final class OwnerRoutingTransport implements StartsRemoteReadsInterface
{
    /**
     * @param array<string, RemoteTransportInterface> $transports owner name => the transport reaching it
     */
    public function __construct(private readonly array $transports) {}

    public function start(array $requests): void
    {
        foreach ($this->groups($requests) as $group) {
            if ($group['transport'] instanceof StartsRemoteReadsInterface) {
                $group['transport']->start(\array_values($group['requests']));
            }
        }
    }

    public function progress(): void
    {
        $progressed = [];
        foreach ($this->transports as $transport) {
            if ($transport instanceof StartsRemoteReadsInterface && !isset($progressed[\spl_object_id($transport)])) {
                $progressed[\spl_object_id($transport)] = true;
                $transport->progress();
            }
        }
    }

    public function send(array $requests): array
    {
        $groups = $this->groups($requests);

        $documents = [];
        foreach ($groups as $group) {
            $indices = \array_keys($group['requests']);
            foreach ($group['transport']->send(\array_values($group['requests'])) as $position => $document) {
                $documents[$indices[$position]] = $document;
            }
        }
        \ksort($documents);

        return \array_values($documents);
    }

    /**
     * `$requests` grouped by the transport reaching each one's owner, keeping each
     * request's index.
     *
     * @param list<RemoteRequest> $requests
     *
     * @return array<int, array{transport: RemoteTransportInterface, requests: array<int, RemoteRequest>}>
     */
    private function groups(array $requests): array
    {
        $groups = [];
        foreach ($requests as $index => $request) {
            $transport = $this->transports[$request->owner] ?? throw new \LogicException(\sprintf(
                'No transport reaches the owner "%s". Configure it under json_api.federation.owners.',
                $request->owner,
            ));
            $key = \spl_object_id($transport);
            $groups[$key]['transport'] = $transport;
            $groups[$key]['requests'][$index] = $request;
        }

        return $groups;
    }
}
