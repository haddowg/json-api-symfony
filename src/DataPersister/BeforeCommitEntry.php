<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister;

/**
 * One entity a write touched, as {@see BeforeCommitValidation} tracks it.
 *
 * @internal
 */
final class BeforeCommitEntry
{
    /**
     * The type it is checked as: the one a write wrote it as, else resolved when checked.
     */
    public ?string $type = null;

    /**
     * The batch operation that created or last updated it.
     */
    public ?int $writtenBy = null;

    /**
     * The first batch operation that named or queued it.
     */
    public ?int $namedBy = null;

    /**
     * The `lid` of the batch operation that created it.
     */
    public ?string $lid = null;

    /**
     * Whether it is the resource whose document a single write sent.
     */
    public bool $primary = false;

    public bool $deleted = false;

    public function __construct(public readonly object $entity) {}
}
