<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Server;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\DataProvider\PivotAwareProviderInterface;

/**
 * Checks that a `belongsToMany` declaring stored pivot fields has a provider that reads its
 * pivot rows. Every member of a rendered pivot linkage carries its `meta.pivot`, and the
 * provider of the relation's related type reads the stored values, so one that can't would
 * render members without the pivot the OpenAPI document promises.
 *
 * An inverse relation (`BelongsToMany::inverseOf()`) needs such a provider for its owner
 * type whether or not it carries a pivot field, since that provider either queries the link
 * rows or says it doesn't, and the owners are then scanned in memory.
 *
 * @internal
 */
final class PivotStorageGuard
{
    /**
     * @throws \LogicException when a relation's stored pivot fields have no provider reading them
     */
    public static function check(DataProviderRegistry $providers, string $type, AbstractResource $resource): void
    {
        self::checkRelations($providers, $type, $resource->allFields());
    }

    /**
     * {@see check()} for a list of relations declared for `$type`.
     *
     * @param iterable<FieldInterface> $relations
     *
     * @throws \LogicException as {@see check()} does
     */
    public static function checkRelations(DataProviderRegistry $providers, string $type, iterable $relations): void
    {
        foreach ($relations as $relation) {
            if ($relation instanceof BelongsToMany && $relation->isInverse()) {
                self::checkInverse($providers, $type, $relation);

                continue;
            }

            $relatedType = $relation instanceof BelongsToMany && $relation->storedPivotFields() !== [] ? ($relation->relatedTypes()[0] ?? null) : null;
            if ($relatedType === null || !$providers->supportsType($relatedType)) {
                continue;
            }

            $provider = $providers->forType($relatedType);
            if ($provider instanceof PivotAwareProviderInterface) {
                continue;
            }

            throw new \LogicException(\sprintf(
                'Relation "%s" on resource type "%s" declares stored pivot fields, but %s, the data provider of its related type "%s", reads no pivot rows. Implement %s on it, so each member of the relation renders its meta.pivot.',
                $relation->name(),
                $type,
                $provider::class,
                $relatedType,
                PivotAwareProviderInterface::class,
            ));
        }
    }

    private static function checkInverse(DataProviderRegistry $providers, string $type, BelongsToMany $relation): void
    {
        $ownerType = $relation->relatedTypes()[0];
        $provider = $providers->supportsType($ownerType) ? $providers->forType($ownerType) : null;
        if ($provider === null || $provider instanceof PivotAwareProviderInterface) {
            return;
        }

        throw new \LogicException(\sprintf(
            'Relation "%s" on resource type "%s" is the inverse of "%s" on type "%s", but %s, the data provider of "%s", reads no link rows. Implement %s on it: supportsPivot() returns true to query them, or false to have every stored "%s" scanned in memory.',
            $relation->name(),
            $type,
            $relation->inverseOf(),
            $ownerType,
            $provider::class,
            $ownerType,
            PivotAwareProviderInterface::class,
            $ownerType,
        ));
    }
}
