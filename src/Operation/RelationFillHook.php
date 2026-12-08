<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Operation;

use haddowg\JsonApi\Resource\Field\HookedRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * Whether a relation declares a `fillUsing()` hook, which then owns how the relationship
 * is written.
 *
 * @internal
 */
final class RelationFillHook
{
    public static function declaredOn(RelationInterface $relation): bool
    {
        return $relation instanceof HookedRelationInterface && $relation->fillsValue();
    }
}
