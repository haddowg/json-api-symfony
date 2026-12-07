<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

/**
 * A provider whose rows can sit in memory before their state is loaded, as a Doctrine
 * proxy does, and that can load many of them at once. The bundle loads the objects a
 * computed (`extractUsing()`) relation's closure returns through it, when a document
 * reads them past their id: the relation is included or eager-loaded, or declares
 * `identifierMeta()`. A provider that doesn't implement it leaves the objects as the
 * closure returned them.
 */
interface LoadsRowsInterface
{
    /**
     * `$rows` in their given order, with every row this provider holds unloaded now
     * loaded, leaving out each one whose row no longer exists. A row that is loaded
     * already, or that this provider doesn't hold, is kept as it is.
     *
     * @param list<object> $rows
     *
     * @return list<object>
     */
    public function loadRows(array $rows): array;
}
