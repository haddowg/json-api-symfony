<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use haddowg\JsonApi\Resource\Field\InverseLinkRows;

/**
 * The resolved Doctrine association entity backing a `belongsToMany` pivot
 * relation, plus how a row of it reaches the parent and the far type.
 *
 * A plain `#[ORM\ManyToMany]` join table holds only the two foreign keys, so it
 * cannot carry a pivot column (`position`, `addedAt`, …). To HAVE pivot fields
 * the join must be modelled as an **association entity** — `PlaylistTrack {
 * position; addedAt; ManyToOne playlist; ManyToOne track }` — with the parent
 * owning a `OneToMany` to it and the entity a `ManyToOne` to the far type. This
 * value object captures that triple so the {@see DoctrineDataProvider} can run the
 * one composable DQL statement
 * `SELECT t, pt FROM <entityClass> pt JOIN pt.<farProperty> t WHERE pt.<parentProperty> = :parent`.
 *
 * The far side is always a `ManyToOne`. The parent side is one too, except on an inverse
 * relation (`BelongsToMany::inverseOf()`), whose rows hold the parent's stored type and key
 * in two fields: there {@see $inverse} says which rows match, and {@see $parentProperty} is
 * the field holding the key. {@see PivotParents} and {@see InverseRowJoin} build the parent
 * side's DQL for either.
 *
 * @see PivotAssociationResolver auto-detects this (or honours the relation's `through()` override)
 */
final readonly class PivotAssociation
{
    /**
     * @param class-string         $entityClass    the association (pivot) entity FQCN
     * @param string               $parentProperty the `ManyToOne` on the entity that points back to the parent, or an inverse relation's id field
     * @param string               $farProperty    the `ManyToOne` on the entity that points at the far (related) type
     * @param InverseLinkRows|null $inverse        the link rows an inverse relation reads, `null` for any other relation
     */
    public function __construct(
        public string $entityClass,
        public string $parentProperty,
        public string $farProperty,
        public ?InverseLinkRows $inverse = null,
    ) {}
}
