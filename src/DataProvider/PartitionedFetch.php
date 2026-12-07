<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use Psr\Log\LoggerInterface;

/**
 * Answers a partitioned page through a type's provider: in one read when the provider
 * implements {@see FetchesPartitionsInterface}, else one
 * {@see DataProviderInterface::fetchCollection()} per value, with the partition filter
 * narrowed to that value.
 *
 * @internal
 */
final class PartitionedFetch
{
    /**
     * @param DataProviderInterface<object> $provider
     *
     * @return PartitionedCollectionResult<object>
     */
    public static function run(DataProviderInterface $provider, string $type, PartitionCriteria $criteria, ?LoggerInterface $logger = null): PartitionedCollectionResult
    {
        if ($provider instanceof FetchesPartitionsInterface) {
            return $provider->fetchPartitioned($type, $criteria);
        }

        $logger?->debug('The {provider} provider of "{type}" does not implement {interface}, so the page partitioned by "{key}" reads one collection per value ({count} reads).', [
            'provider' => $provider::class,
            'type' => $type,
            'interface' => FetchesPartitionsInterface::class,
            'key' => $criteria->key,
            'count' => \count($criteria->values),
        ]);

        $partitions = [];
        foreach ($criteria->values as $value) {
            $partitions[$value] = $provider->fetchCollection($type, $criteria->forValue($value));
        }

        return new PartitionedCollectionResult($partitions);
    }
}
