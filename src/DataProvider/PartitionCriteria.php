<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\PartitionedWindow;
use haddowg\JsonApi\Pagination\WindowInterface;

/**
 * Everything a {@see FetchesPartitionsInterface} needs to answer a partitioned page: the
 * {@see CollectionCriteria} of the whole read, the key the page is partitioned by, the
 * values of that key's filter, and the window the strategy cuts in each partition.
 *
 * The criteria carry the request's filters as sent, so the partition filter holds every
 * value, and {@see $window} as their window. {@see forValue()} narrows them to one
 * partition, which is the read a provider answers that value with.
 */
final readonly class PartitionCriteria
{
    /**
     * @param CollectionCriteria     $criteria the read across every partition, windowed by {@see $window}
     * @param string                 $key      the filter key the page is partitioned by
     * @param non-empty-list<string> $values   the requested values of that filter, distinct, in request order
     * @param WindowInterface        $window   the window each partition is cut by
     */
    public function __construct(
        public CollectionCriteria $criteria,
        public string $key,
        public array $values,
        public WindowInterface $window,
    ) {}

    /**
     * The criteria of a partitioned page: `$criteria` with the inner window of `$window`.
     */
    public static function of(CollectionCriteria $criteria, PartitionedWindow $window): self
    {
        return new self(self::withWindow($criteria, $window->window, $criteria->queryParameters->filter), $window->key, $window->values, $window->window);
    }

    /**
     * The read that answers the partition `$value`: these criteria with the filter
     * {@see $key} narrowed to that one value.
     */
    public function forValue(string $value): CollectionCriteria
    {
        $filter = $this->criteria->queryParameters->filter;
        $filter[$this->key] = $value;

        return self::withWindow($this->criteria, $this->window, $filter);
    }

    /**
     * @param array<array-key, mixed> $filter
     */
    private static function withWindow(CollectionCriteria $criteria, WindowInterface $window, array $filter): CollectionCriteria
    {
        $query = $criteria->queryParameters;

        return new CollectionCriteria(
            new QueryParameters($query->fields, $query->includes, $query->sort, $filter, $query->pagination),
            $criteria->filters,
            $criteria->sorts,
            $window,
            $criteria->defaultSort,
            $criteria->aliasOf,
            $criteria->wantsCount,
            $criteria->request,
            $criteria->paths,
        );
    }
}
