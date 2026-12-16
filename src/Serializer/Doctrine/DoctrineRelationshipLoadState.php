<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Serializer\Doctrine;

use Doctrine\Common\Collections\AbstractLazyCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Mapping\MappingException as PersistenceMappingException;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApiBundle\DataPersister\Doctrine\WrittenPivotRelations;
use haddowg\JsonApiBundle\DataProvider\Doctrine\PivotAssociationResolver;

/**
 * The reference Doctrine load-state predicate: answers, **without triggering a
 * load**, whether a relation's linkage is already in memory for a managed
 * entity, so a lazy relation
 * ({@see RelationInterface::emitsDataOnlyWhenLoaded()} — the per-type default) can
 * omit its `data` member rather than force a lazy round-trip just to render
 * identifiers.
 *
 * The decision is by cardinality:
 *
 *  - **To-many** ({@see RelationInterface::isToMany()}): loaded only when the
 *    backing association is an already-initialised collection. The association
 *    property is read off the entity and, when it is a Doctrine
 *    {@see \Doctrine\ORM\PersistentCollection} (an {@see AbstractLazyCollection}),
 *    its `isInitialized()` is consulted directly — which neither iterates nor
 *    initialises it. A plain array/`ArrayCollection` (a freshly-instantiated,
 *    not-yet-persisted entity, or an eager fetch) counts as loaded.
 *
 *  - **To-one**: an owner-side `BelongsTo` or `MorphTo` is always loaded. A lazy
 *    `ManyToOne` proxy already carries its identifier, so emitting the linkage reads the
 *    key off the proxy and never triggers a database load. A `HasOne` is loaded when
 *    its target is in memory: always on the inverse side of a one-to-one, which Doctrine
 *    loads with the parent, and on the owning side once the proxy is initialised.
 *
 * The JSON:API relationship maps to its storage association by the relation
 * field's {@see \haddowg\JsonApi\Resource\Field\FieldInterface::column()} (the
 * backing property name); a relation whose column does not name a Doctrine
 * association on the entity — or a non-entity model the entity manager does not
 * manage — is treated as loaded, so the predicate never changes behaviour for a
 * relation it cannot reason about. A `belongsToMany` read through an association
 * entity's rows is the exception: nothing holds its members but the pivot query, so it
 * is loaded only when the request wrote it ({@see WrittenPivotRelations}).
 *
 * Wired (through core's {@see \haddowg\JsonApi\Server\Server::withRelationshipLoadState()})
 * only on a Doctrine kernel; absent otherwise, in which case core treats every
 * relation as loaded.
 */
final class DoctrineRelationshipLoadState implements RelationshipLoadStateInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?WrittenPivotRelations $writtenPivotRelations = null,
    ) {}

    public function isRelationshipLoaded(mixed $model, RelationInterface $relation): bool
    {
        if (!$relation->isToMany()) {
            return $this->isToOneLoaded($model, $relation);
        }

        if (!\is_object($model)) {
            return true;
        }

        $metadata = $this->metadataFor($model);
        if ($metadata === null) {
            return true;
        }

        $association = $relation->column();
        if ($association === null || !$metadata->isCollectionValuedAssociation($association)) {
            // The entity holds nothing under this name. The members of a relation read
            // through an association entity's rows only ever come from a query, so it is
            // loaded only when this request wrote it, as a plain to-many's collection is.
            // Any other value is the model's own and emits as it always has.
            return !PivotAssociationResolver::readsRows($relation)
                || $this->writtenPivotRelations?->has($model, $relation->name()) === true;
        }

        // getReflectionProperty() spans the whole supported doctrine/orm
        // ^2.20 || ^3.0 range; the non-deprecated getPropertyAccessor() only exists
        // in newer 3.x, so it cannot be used yet. The deprecation is
        // docblock-only (no runtime notice); revisit when the ORM floor rises.
        $reflection = $metadata->getReflectionProperty($association);
        if ($reflection === null || !$reflection->isInitialized($model)) {
            return true;
        }

        $collection = $reflection->getValue($model);

        // A PersistentCollection is an AbstractLazyCollection: isInitialized()
        // answers without iterating or initialising it. Any other Collection
        // (e.g. an ArrayCollection on a not-yet-persisted entity, or an already
        // eager-fetched association) is materialised, so it counts as loaded.
        if ($collection instanceof AbstractLazyCollection) {
            return $collection->isInitialized();
        }

        return true;
    }

    /**
     * Whether a lazy to-one's target is in memory. Core asks only for a `HasOne`: an
     * owner-side `BelongsTo` or `MorphTo` always emits its identifier.
     *
     * On the inverse side of a one-to-one Doctrine can't make a proxy, so it loads the
     * target, or finds there is none, as it hydrates the parent: that side is loaded. On
     * the owning side the parent holds a key and, until something reads the target, an
     * uninitialised proxy: that side is loaded only once the proxy is.
     */
    private function isToOneLoaded(mixed $model, RelationInterface $relation): bool
    {
        // An owner-side to-one emits its identifier whatever is loaded.
        if (!\is_object($model) || !$relation->emitsDataOnlyWhenLoaded()) {
            return true;
        }

        $metadata = $this->metadataFor($model);
        $association = $relation->column();
        if ($metadata === null || $association === null || !$metadata->hasAssociation($association) || !$metadata->isSingleValuedAssociation($association)) {
            return true;
        }

        $reflection = $metadata->getReflectionProperty($association);
        if ($reflection === null || !$reflection->isInitialized($model)) {
            return false;
        }

        $target = $reflection->getValue($model);
        if (!\is_object($target)) {
            return $metadata->isAssociationInverseSide($association);
        }

        return !$this->entityManager->getUnitOfWork()->isUninitializedObject($target);
    }

    /**
     * The Doctrine metadata for `$model`, or null when the entity manager does
     * not manage its class (a non-entity model the predicate must not touch).
     *
     * @return \Doctrine\ORM\Mapping\ClassMetadata<object>|null
     */
    private function metadataFor(object $model): ?\Doctrine\ORM\Mapping\ClassMetadata
    {
        try {
            return $this->entityManager->getClassMetadata($model::class);
        } catch (\Doctrine\ORM\Mapping\MappingException|PersistenceMappingException) {
            // ORM 2 throws its own MappingException for an unmapped class, ORM 3 the persistence one.
            return null;
        }
    }
}
