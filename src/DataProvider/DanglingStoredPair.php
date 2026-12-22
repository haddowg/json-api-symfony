<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

/**
 * A stored polymorphic pair names a primary key no row of its type holds, so it has no
 * wire id to render. Whether the row exists is checked without any scope, so this is a
 * fault in the data, never a row the caller may not see, and it renders as a `500`.
 */
final class DanglingStoredPair extends \LogicException
{
    public function __construct(string $relation, string $parentType, string $targetType, string $key)
    {
        parent::__construct(\sprintf(
            'Relation "%s" of type "%s" stores a pair naming the "%s" primary key "%s", which no row holds, so it has no id to render. Fix or remove the stored pair.',
            $relation,
            $parentType,
            $targetType,
            $key,
        ));
    }
}
