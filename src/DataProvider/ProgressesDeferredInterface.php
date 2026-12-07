<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

/**
 * A {@see DefersBatchesInterface} provider whose queued reads are already under way, such as
 * requests to another service it starts as it queues them. The {@see RelatedIncludeBatcher}
 * calls {@see progressDeferred()} after each step of an include level while a step waits on
 * the provider, so the reads move along during the level's other work.
 */
interface ProgressesDeferredInterface extends DefersBatchesInterface
{
    /**
     * Moves the queued reads along without waiting for any of them.
     */
    public function progressDeferred(): void;
}
