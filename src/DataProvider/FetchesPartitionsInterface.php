<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Collection\PartitionedCollectionResult;

/**
 * A provider that answers a partitioned page in one read. A collection read sent with
 * `page[partition]=<key>` asks for one page per value of the list filter `<key>`, and the
 * {@see \haddowg\JsonApiBundle\Operation\CrudOperationHandler} hands it here when the
 * type's provider implements this. A provider that doesn't is asked through
 * {@see DataProviderInterface::fetchCollection()} once per value instead, which is
 * correct but costs a query per partition.
 *
 * The reference Doctrine provider windows every partition in one `ROW_NUMBER` query
 * partitioned by the filter's column, and the in-memory provider pages its rows per value.
 */
interface FetchesPartitionsInterface
{
    /**
     * Each requested value's page of `$type`: the rows {@see DataProviderInterface::fetchCollection()}
     * would return for `$criteria->forValue($value)`, windowed by `$criteria->window`. The
     * result for a value carries a `total` when `$criteria->criteria->wantsCount` asks
     * for one, else `hasMore`, and a cursor window's result is a
     * {@see \haddowg\JsonApi\Collection\CursorCollectionResult}. A value left out reads as
     * an empty partition. A row in several partitions is returned in each.
     *
     * @return PartitionedCollectionResult<object>
     *
     * @throws \haddowg\JsonApi\Exception\FilterParamUnrecognized when a requested filter key is not declared
     * @throws \haddowg\JsonApi\Exception\SortParamUnrecognized   when a requested sort field is not declared
     */
    public function fetchPartitioned(string $type, PartitionCriteria $criteria): PartitionedCollectionResult;
}
