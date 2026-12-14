<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister;

/**
 * A persister that keeps the relationship writes it is handed with `$flush = false` in
 * memory until the write's before hooks have run. The rows a write adds, removes or
 * moves change on the models straight away, so a hook sees the new members, but nothing
 * reaches storage until {@see writeDeferred()}, or the persister's next
 * {@see DataPersisterInterface::create()} or {@see DataPersisterInterface::update()}.
 *
 * The relationship endpoint calls {@see writeDeferred()} after `BeforeRelationshipCommit`.
 * A persister that doesn't implement this interface is handed `$flush = true` there, and
 * writes the change as it applies it.
 */
interface DefersRelationshipWritesInterface
{
    /**
     * Holds a write the handler makes through another persister, such as the foreign keys a
     * related type's persister writes, to run with this persister's held writes. A store that
     * keeps nothing apart from the models may run it at once.
     *
     * @param \Closure(): void $write
     */
    public function defer(\Closure $write): void;

    /**
     * Writes every relationship change held since the last write. Link rows and positions
     * go in the passes that keep a unique owner and position key: removed rows and new rows
     * parked past every position in use, then the rows that move at a temporary position,
     * then every row at its final one. With nothing held it does nothing, so calling it
     * again is harmless. A transaction should refuse to commit while writes made inside it
     * are still held.
     */
    public function writeDeferred(): void;
}
