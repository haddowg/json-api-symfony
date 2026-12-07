<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTransportInterface;

/**
 * A transport that can start a read before {@see send()} asks for its answer, so the read is
 * in flight while the caller does other work. The remote provider starts each read as it
 * queues it, and moves the started reads along between the steps of an include level.
 *
 * A transport that doesn't implement it sends each read when {@see send()} is called.
 */
interface StartsRemoteReadsInterface extends RemoteTransportInterface
{
    /**
     * Starts each read and returns without waiting for its answer. A later {@see send()} of
     * an equal read, with the same owner, URI and headers, takes the started one instead of
     * sending it again, and a read already started isn't started twice.
     *
     * @param list<RemoteRequest> $requests
     */
    public function start(array $requests): void;

    /**
     * Moves the started reads along without waiting for them: connecting, sending, and
     * taking in what has arrived.
     */
    public function progress(): void;
}
