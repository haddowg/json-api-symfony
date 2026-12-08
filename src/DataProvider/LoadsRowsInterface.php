<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

/**
 * A provider whose rows can sit in memory before their state is loaded, as a Doctrine
 * proxy or lazy collection does, and that can load many of them at once. The bundle loads
 * what a computed (`extractUsing()`) relation's closure returns through it, one level of
 * a document at a time. A provider that doesn't implement it leaves the values as the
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

    /**
     * Loads the members of every collection in `$collections` that this provider holds
     * unloaded, together, so iterating each one afterwards runs no query. A collection
     * that is loaded already, or that this provider doesn't hold, is left as it is.
     *
     * @param list<object> $collections
     */
    public function loadCollections(array $collections): void;

    /**
     * Whether reading `$property` off a row of `$type` reads only its identifier, which an
     * unloaded row already holds, so rendering the row's id loads nothing. The bundle
     * loads a linkage-only relation's rows first when its related type's id reads any
     * other property.
     */
    public function identifies(string $type, string $property): bool;
}
