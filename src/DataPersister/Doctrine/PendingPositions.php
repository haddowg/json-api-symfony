<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister\Doctrine;

/**
 * The positions one relationship write has set on its rows in memory and not yet
 * written, so {@see DoctrineDataPersister} can write them in passes after the before
 * hooks. Every row already holds its final position; the passes take each row there
 * without two rows sharing an owner and position at any flush.
 *
 * Rows are keyed by whatever the write keyed them by.
 *
 * @internal
 */
final readonly class PendingPositions
{
    /**
     * @param string                   $column    the field each row keeps its position in
     * @param array<array-key, object> $rows      every row whose position changes
     * @param array<array-key, int>    $final     each of those rows' final position
     * @param array<array-key, int>    $stored    the position each existing row holds in storage
     * @param array<array-key, int>    $temporary the position each moving row passes through
     * @param int                      $parked    the offset a new row waits at, past every position in use and every temporary one
     */
    public function __construct(
        public string $column,
        public array $rows,
        public array $final,
        public array $stored,
        public array $temporary,
        public int $parked,
    ) {}

    /**
     * The offset past every position in `$positions`, so a row parked at it plus its final
     * position collides with nothing.
     *
     * @param iterable<int> ...$positions
     */
    public static function parkingOffset(iterable ...$positions): int
    {
        $highest = -1;
        foreach ($positions as $set) {
            foreach ($set as $position) {
                $highest = \max($highest, $position);
            }
        }

        return $highest + 1;
    }
}
