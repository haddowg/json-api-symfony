<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

/**
 * The column a partitioned page's rows are windowed by: the DQL that reads it on each row,
 * the association joined to reach it when the partition filter compares a related id, and
 * which requested values each stored key belongs to.
 *
 * @internal
 */
final readonly class PartitionColumn
{
    public const string JOIN_ALIAS = 'jsonapi_partition';

    /**
     * @param string                       $select      the DQL each row's key is read by
     * @param \Closure(mixed): ?string     $keyOf       the comparable key of a stored value
     * @param array<string, list<string>>  $valuesByKey the requested values each comparable key belongs to
     * @param ?string                      $association the root association joined as {@see JOIN_ALIAS}, or null when the column is the root's own
     * @param ?string                      $joinCondition the condition the join is restricted by
     */
    public function __construct(
        public string $select,
        public \Closure $keyOf,
        public array $valuesByKey,
        public ?string $association = null,
        public ?string $joinCondition = null,
    ) {}

    /**
     * The requested values `$stored` belongs to, or null when it matches none, which a
     * caller reads as a column it can't map back and answers another way.
     *
     * @return list<string>|null
     */
    public function valuesOf(mixed $stored): ?array
    {
        $key = ($this->keyOf)($stored);

        return $key === null ? null : $this->valuesByKey[$key] ?? null;
    }
}
