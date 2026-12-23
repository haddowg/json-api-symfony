<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister\Doctrine;

/**
 * The relations a request wrote whose value the parent entity doesn't hold under their
 * own name, by that parent.
 *
 * A relation read through an association entity's rows, or computed by `extractUsing()`,
 * leaves nothing on the parent to show a write just set it. A plain to-many's collection
 * does show it, and the write's response renders that linkage. This keeps the same answer
 * for the others.
 *
 * @internal
 */
final class WrittenRelations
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
