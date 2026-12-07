<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

/**
 * A data provider whose reads can wait for one another, so the reads of one include level
 * go out together.
 *
 * Inside a read, the provider queues the work instead of running it, and returns the value
 * of a {@see Deferred} it creates for that work:
 *
 *     $deferred = new Deferred($this);
 *     $this->queue[] = [$work, $deferred];
 *
 *     return $deferred->wait();
 *
 * While the {@see RelatedIncludeBatcher} runs an include level, `wait()` pauses the level's
 * step that made the read. Once every step of the level has started, the batcher calls
 * {@see settleDeferred()} on each provider a step waits on, and the provider runs its whole
 * queue at once and resolves each deferred. Outside an include level, `wait()` calls
 * {@see settleDeferred()} straight away, so the read runs as if it were never queued.
 *
 * The SPI methods keep their return types: a read still returns its value, only later.
 */
interface DefersBatchesInterface
{
    /**
     * Runs every read this provider queued and resolves each one's {@see Deferred}, leaving
     * the queue empty.
     */
    public function settleDeferred(): void;
}
