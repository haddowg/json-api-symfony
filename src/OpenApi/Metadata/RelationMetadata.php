<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\OpenApi\Metadata;

use haddowg\JsonApi\OpenApi\Metadata\DeclaresAlwaysCounted;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDeprecatedRelation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDetachmentRefusal;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresDroppedFilterDefaults;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresFixedMembership;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresIdentifiedMembers;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresIdentifierMeta;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresLinkageResolution;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresMemberMoveRefusal;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresPolymorphicRelation;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresQueriedMembers;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationDefaultSort;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationExampleId;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationUriFieldName;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationWriteDescription;
use haddowg\JsonApi\OpenApi\Metadata\DeclaresWriteOnlyRelation;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Deprecatable;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\DefaultSortedRelationInterface;
use haddowg\JsonApi\Resource\Field\DropsFilterDefaultsInterface;
use haddowg\JsonApi\Resource\Field\ExemplifiedRelationInterface;
use haddowg\JsonApi\Resource\Field\GuardsMembershipInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\WriteDescribedRelationInterface;
use haddowg\JsonApi\Resource\Sort\SortMatcher;
use haddowg\JsonApiBundle\DataProvider\PivotFields;
use haddowg\JsonApiBundle\DataProvider\Polymorphism;
use haddowg\JsonApiBundle\DataProvider\RelatedReadRouter;
use haddowg\JsonApiBundle\DataProvider\RelationCriteriaFactory;

/**
 * Adapts a core {@see RelationInterface} (a resource's relation field, or a
 * standalone-registered relation) to the OpenAPI {@see RelationMetadataInterface}
 * the projector consumes.
 *
 * Most accessors delegate straight to the relation's own already-resolved facts
 * (endpoint exposure, mutation flags, includability, filters/sorts). The two
 * derived facts — the related-collection page {@see Schema} and the related-
 * endpoint includable paths — are resolved by the {@see MetadataSource} (which has
 * the {@see \haddowg\JsonApi\Server\Server} fallback chain + the relation graph) and
 * passed in, as is whether that paginator counts on every request.
 *
 * The related type's filter defaults the relation drops through
 * `withoutFilterDefaults()` are read off core's {@see DropsFilterDefaultsInterface},
 * so the projector leaves them off the relation's endpoints.
 *
 * Whether the data layer can refuse to detach a member or miss a resource the linkage
 * names is resolved by the {@see MetadataSource} from the owning type's persister and
 * the related types' providers.
 */
final readonly class RelationMetadata implements RelationMetadataInterface, DeclaresWriteOnlyRelation, DeclaresDeprecatedRelation, DeclaresRelationUriFieldName, DeclaresAlwaysCounted, DeclaresRelationExampleId, DeclaresPolymorphicRelation, DeclaresIdentifiedMembers, DeclaresQueriedMembers, DeclaresIdentifierMeta, DeclaresRelationDefaultSort, DeclaresFixedMembership, DeclaresDroppedFilterDefaults, DeclaresDetachmentRefusal, DeclaresLinkageResolution, DeclaresMemberMoveRefusal, \haddowg\JsonApi\OpenApi\Metadata\DeclaresOpenRelationMeta, DeclaresRelationWriteDescription
{
    /**
     * @param list<string> $relatedIncludablePaths the related type's includable paths (resolved by the source)
     * @param bool         $ownerServesEndpoints   false when the owning type is related-only, so neither endpoint exists
     * @param ?AbstractResource $relatedResource    a monomorphic to-many's related resource, where a positioned relation's field lives
     * @param \Closure(): bool|null $canRefuseDetachment whether the persister can refuse to leave a member without its required parent, read only when the projection asks; null answers yes
     * @param \Closure(): bool|null $canMissLinkage      whether linkage can name a related resource the data layer answers `404` for, read only when the projection asks; null answers yes
     * @param \Closure(): bool|null $canRefuseMemberMove whether a write can be refused for moving a member that may not change parent, read only when the projection asks; null answers no
     */
    public function __construct(
        private RelationInterface $relation,
        private ?Schema $pageSchema,
        private array $relatedIncludablePaths,
        private bool $alwaysCounts = false,
        private bool $ownerServesEndpoints = true,
        private ?AbstractResource $relatedResource = null,
        private ?\Closure $canRefuseDetachment = null,
        private ?\Closure $canMissLinkage = null,
        private ?\Closure $canRefuseMemberMove = null,
    ) {}

    /**
     * The relation definition this metadata describes.
     */
    public function relation(): RelationInterface
    {
        return $this->relation;
    }

    public function canRefuseDetachment(): bool
    {
        return $this->canRefuseDetachment === null || ($this->canRefuseDetachment)();
    }

    public function canMissLinkage(): bool
    {
        return $this->canMissLinkage === null || ($this->canMissLinkage)();
    }

    public function canRefuseMemberMove(): bool
    {
        return $this->canRefuseMemberMove !== null && ($this->canRefuseMemberMove)();
    }

    public function name(): string
    {
        return $this->relation->name();
    }

    public function uriFieldName(): string
    {
        return $this->relation instanceof AbstractRelationValue ? $this->relation->uriFieldName() : $this->relation->name();
    }

    public function relatedTypes(): array
    {
        return $this->relation->relatedTypes();
    }

    /**
     * A `MorphTo` or `MorphToMany` over one type is projected as a union, as it is
     * served.
     */
    public function isPolymorphic(): bool
    {
        return Polymorphism::of($this->relation);
    }

    public function storesIdentifiers(): bool
    {
        return RelatedReadRouter::identifiesMembers($this->relation);
    }

    public function isQueried(): bool
    {
        return RelatedReadRouter::identifiesMembers($this->relation) && $this->relation->isQueried();
    }

    public function isToMany(): bool
    {
        return $this->relation->isToMany();
    }

    public function description(): ?string
    {
        return $this->relation->getDescription();
    }

    public function writeDescription(): ?string
    {
        return $this->relation instanceof WriteDescribedRelationInterface ? $this->relation->getWriteDescription() : null;
    }

    /**
     * Only an unconditional `writeOnly()`: a predicate-gated relation stays in the
     * superset document, as a predicate-gated attribute does.
     */
    public function isWriteOnly(): bool
    {
        return $this->relation->isWriteOnly();
    }

    public function isDeprecated(): bool
    {
        return $this->relation instanceof Deprecatable && $this->relation->isDeprecated();
    }

    public function isIncludable(): bool
    {
        return $this->relation->isIncludable();
    }

    public function exposesRelatedEndpoint(): bool
    {
        return $this->ownerServesEndpoints && $this->relation->exposesRelatedEndpoint();
    }

    public function exposesRelationshipEndpoint(): bool
    {
        return $this->ownerServesEndpoints && $this->relation->exposesRelationshipEndpoint();
    }

    public function allowsReplace(): bool
    {
        return $this->relation->allowsReplace();
    }

    public function allowsAdd(): bool
    {
        return $this->relation->allowsAdd();
    }

    public function allowsRemove(): bool
    {
        return $this->relation->allowsRemove();
    }

    public function fixesMembership(): bool
    {
        return $this->relation instanceof GuardsMembershipInterface && $this->relation->fixesMembership();
    }

    public function isCountable(): bool
    {
        return $this->relation->isCountable();
    }

    public function securityRead(): string|bool|null
    {
        return $this->relation->securityRead();
    }

    public function securityMutate(): string|bool|null
    {
        return $this->relation->securityMutate();
    }

    public function pageSchema(): ?Schema
    {
        return $this->pageSchema;
    }

    public function alwaysCounts(): bool
    {
        return $this->alwaysCounts;
    }

    public function exampleId(): ?string
    {
        return $this->relation instanceof ExemplifiedRelationInterface ? $this->relation->exampleId() : null;
    }

    public function filters(): array
    {
        return $this->relation->allFilters();
    }

    public function sorts(): array
    {
        // A belongsToMany's pivot fields contribute an auto-derived `?sort=<field>`
        // vocabulary the runtime honours on this relation's related/relationship
        // endpoints (RelationCriteriaFactory merges PivotFields::sortsFor when the
        // pivot-aware provider sets includePivotFields). Surface them here so the
        // OpenAPI `sort` enum advertises them too — mirroring how the pivot FILTERS,
        // being author-declared in filters(), are already advertised. Empty for a
        // non-pivot relation (docs/openapi.md).
        return SortMatcher::merge(RelationCriteriaFactory::relationSorts($this->relation, $this->relatedResource), PivotFields::sortsFor($this->relation));
    }

    /**
     * Only the relation's own order: the related type's default isn't the relation's
     * to document.
     */
    public function defaultSort(): array
    {
        return $this->relation instanceof DefaultSortedRelationInterface ? $this->relation->defaultSort() : [];
    }

    public function dropsAllFilterDefaults(): bool
    {
        return $this->relation instanceof DropsFilterDefaultsInterface && $this->relation->dropsAllFilterDefaults();
    }

    public function droppedFilterDefaults(): array
    {
        return $this->relation instanceof DropsFilterDefaultsInterface ? $this->relation->droppedFilterDefaults() : [];
    }

    public function relatedIncludablePaths(): array
    {
        return $this->relatedIncludablePaths;
    }

    public function pivotFields(): array
    {
        // A belongsToMany relation's declared pivot fields (real FieldInterface
        // definitions) — the same source PivotFields::sortsFor() derives the pivot
        // sort vocabulary from. Empty for any non-pivot relation, so the projector
        // types meta.pivot only where the runtime actually renders it.
        return PivotFields::declaredFor($this->relation);
    }

    public function pivotAdditionalProperties(): ?\haddowg\JsonApi\Resource\Field\AdditionalProperties
    {
        return $this->relation instanceof \haddowg\JsonApi\Resource\Field\PivotRelationInterface ? $this->relation->pivotAdditionalProperties() : null;
    }

    public function identifierMetaAdditionalProperties(): ?\haddowg\JsonApi\Resource\Field\AdditionalProperties
    {
        return $this->relation instanceof AbstractRelationValue ? $this->relation->identifierMetaAdditionalProperties() : null;
    }

    public function identifierMetaFields(): array
    {
        return $this->relation instanceof AbstractRelationValue ? $this->relation->identifierMetaFields() : [];
    }
}
