<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteTransportInterface;

/**
 * Hands each read to the transport its owner is configured with, an HTTP one or an
 * in-process one, and answers in the order the reads came in. The reads for one
 * transport go to it in one call, so the HTTP transport still sends them together.
 */
final class OwnerRoutingTransport implements RemoteTransportInterface
{
    /**
     * @param array<string, RemoteTransportInterface> $transports owner name => the transport reaching it
     */
    public function __construct(private readonly array $transports) {}

    public function send(array $requests): array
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
}
