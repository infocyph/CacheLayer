<?php

declare(strict_types=1);

namespace Infocyph\CacheLayer\Cluster;

use Infocyph\CacheLayer\Cluster\Exception\ClusterConfigurationException;

final readonly class ClusterCacheConfig
{
    /**
     * @param string $transportIdentity Durable history generation; rotate to a never-used value after history reset.
     * @throws ClusterConfigurationException
     */
    public function __construct(
        public string $cluster,
        public string $nodeId,
        public string $transportIdentity,
        public int $consumerBatchSize = 1_000,
        public bool $invalidateLocallyFirst = true,
        public ?int $maxInvalidationLagSeconds = null,
        public bool $coalesceInvalidations = false,
    ) {
        ClusterInput::cluster($cluster);
        ClusterInput::nodeId($nodeId);
        ClusterInput::transportIdentity($transportIdentity);

        if ($consumerBatchSize < 1) {
            throw new ClusterConfigurationException('The consumer batch size must be greater than zero.');
        }
        if ($maxInvalidationLagSeconds !== null && $maxInvalidationLagSeconds < 0) {
            throw new ClusterConfigurationException('The maximum invalidation lag must be zero or greater.');
        }
    }
}
