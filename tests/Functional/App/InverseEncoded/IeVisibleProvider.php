<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiBundle\DataProvider\AbstractDataProvider;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\DataProvider\PivotAwareProviderInterface;
use haddowg\JsonApiBundle\DataProvider\PivotCollectionResult;
use haddowg\JsonApiBundle\DataProvider\PivotCursorCollectionResult;

/**
 * The in-memory mixtapes or shelves without the hidden ones. It queries no pivot rows, so an
 * inverse relation's owners are scanned.
 *
 * @extends AbstractDataProvider<object>
 *
 * @implements PivotAwareProviderInterface<object>
 */
final class IeVisibleProvider extends AbstractDataProvider implements PivotAwareProviderInterface
{
    public function __construct(private readonly string $type) {}

    public function supports(string $type): bool
    {
        return $type === $this->type;
    }

    public function fetchOne(string $type, string $id): ?object
    {
        $owner = IeInMemoryKernel::provider($type)->fetchOne($type, $id);

        return ($owner instanceof IeMixtape || $owner instanceof IeShelf) && !$owner->hidden ? $owner : null;
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        $visible = \array_values(\array_filter(
            IeInMemoryKernel::provider($type)->store()->all(),
            static fn(object $owner): bool => ($owner instanceof IeMixtape || $owner instanceof IeShelf) && !$owner->hidden,
        ));

        return (new InMemoryDataProvider($type, $visible))->fetchCollection($type, $criteria);
    }

    public function scopesRelatedReads(RelationInterface $relation): bool
    {
        return true;
    }

    public function supportsPivot(string $relatedType, RelationInterface $relation): bool
    {
        return false;
    }

    public function fetchRelatedPivotCollection(string $relatedType, object $parent, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): PivotCollectionResult|PivotCursorCollectionResult
    {
        throw new \LogicException('The owners query no pivot rows.');
    }

    public function fetchRelatedPivotMap(string $parentType, string $relatedType, object $parent, RelationInterface $relation): array
    {
        return [];
    }

    public function fetchRelatedPivotMapBatch(string $parentType, string $relatedType, array $parents, RelationInterface $relation): array
    {
        return [];
    }
}
