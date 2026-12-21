<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\DataProviderInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineDataProvider;
use haddowg\JsonApiBundle\DataProvider\PivotAwareProviderInterface;
use haddowg\JsonApiBundle\DataProvider\PivotCollectionResult;
use haddowg\JsonApiBundle\DataProvider\PivotCursorCollectionResult;
use haddowg\JsonApiBundle\DataProvider\RelatedBatch;
use haddowg\JsonApiBundle\DataProvider\ScopesRelatedReadsInterface;

/**
 * An application provider for `ak-artists`, or another type, that delegates to the Doctrine provider, as one
 * overriding a single type while Doctrine keeps its rows does. It implements none of the
 * optional interfaces but the ones saying whether it scopes related reads and reading its
 * pivot rows.
 *
 * @implements PivotAwareProviderInterface<object>
 *
 * @implements DataProviderInterface<object>
 */
final class AkWrappingArtistProvider implements DataProviderInterface, ScopesRelatedReadsInterface, PivotAwareProviderInterface
{
    /**
     * @param string|null $hidden the name of a row this provider hides, though Doctrine would serve it
     */
    public function __construct(private readonly DoctrineDataProvider $doctrine, private readonly ?string $hidden = null, private readonly string $type = 'ak-artists') {}

    public function supports(string $type): bool
    {
        return $type === $this->type;
    }

    public function scopesRelatedReads(RelationInterface $relation): bool
    {
        return $this->hidden !== null || $this->doctrine->scopesRelatedReads($relation);
    }

    public function fetchOne(string $type, string $id): ?object
    {
        $row = $this->doctrine->fetchOne($type, $id);

        return $this->hides($row) ? null : $row;
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        $result = $this->doctrine->fetchCollection($type, $criteria);

        return $this->hidden === null ? $result : new CollectionResult(\array_values(\array_filter(
            \is_array($result->items) ? $result->items : \iterator_to_array($result->items, false),
            fn(mixed $row): bool => !$this->hides($row),
        )));
    }

    private function hides(mixed $row): bool
    {
        return ($row instanceof AkArtist || $row instanceof AkLabel) && $row->name === $this->hidden;
    }

    public function fetchRelatedCollection(string $relatedType, object $parent, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): CollectionResult
    {
        return $this->doctrine->fetchRelatedCollection($relatedType, $parent, $relation, $criteria, $request);
    }

    public function fetchRelatedCollectionBatch(string $parentType, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): RelatedBatch
    {
        return $this->doctrine->fetchRelatedCollectionBatch($parentType, $parents, $relation, $criteria, $request);
    }

    public function countRelated(string $type, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): array
    {
        return $this->doctrine->countRelated($type, $parents, $relation, $criteria, $request);
    }

    public function relatedToOneMatches(string $relatedType, object $related, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): bool
    {
        return $this->doctrine->relatedToOneMatches($relatedType, $related, $relation, $criteria, $request);
    }

    public function relatedToOneMatchesBatch(string $parentType, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): array
    {
        return $this->doctrine->relatedToOneMatchesBatch($parentType, $parents, $relation, $criteria, $request);
    }

    public function fetchRelationshipPivot(string $type, object $parent, RelationInterface $relation): array
    {
        return $this->doctrine->fetchRelationshipPivot($type, $parent, $relation);
    }

    public function supportsPivot(string $relatedType, RelationInterface $relation): bool
    {
        return $this->doctrine->supportsPivot($relatedType, $relation);
    }

    public function fetchRelatedPivotCollection(string $relatedType, object $parent, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): PivotCollectionResult|PivotCursorCollectionResult
    {
        return $this->doctrine->fetchRelatedPivotCollection($relatedType, $parent, $relation, $criteria, $request);
    }

    public function fetchRelatedPivotMap(string $parentType, string $relatedType, object $parent, RelationInterface $relation): array
    {
        return $this->doctrine->fetchRelatedPivotMap($parentType, $relatedType, $parent, $relation);
    }

    public function fetchRelatedPivotMapBatch(string $parentType, string $relatedType, array $parents, RelationInterface $relation): array
    {
        return $this->doctrine->fetchRelatedPivotMapBatch($parentType, $relatedType, $parents, $relation);
    }
}
