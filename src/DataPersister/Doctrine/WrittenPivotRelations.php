<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister\Doctrine;

/**
 * The pivot relations a request wrote, by the parent entity that holds them.
 *
 * A relation read through an association entity's rows is never held under its own name
 * on the parent, so nothing shows a write just set its members. A plain to-many's
 * collection does show it, and the write's response renders that linkage. This keeps the
 * same answer for a pivot relation.
 *
 * @internal
 */
final class WrittenPivotRelations
{
    /**
     * @var \WeakMap<object, array<string, true>>
     */
    private \WeakMap $written;

    public function __construct()
    {
        $this->written = new \WeakMap();
    }

    public function mark(object $parent, string $relation): void
    {
        $names = $this->written[$parent] ?? [];
        $names[$relation] = true;
        $this->written[$parent] = $names;
    }

    public function has(object $parent, string $relation): bool
    {
        return isset($this->written[$parent][$relation]);
    }

    public function reset(): void
    {
        $this->written = new \WeakMap();
    }
}
