<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Federation;

use haddowg\JsonApi\Remote\RemoteResourceObject;

/**
 * A local lead holding a campaign the `crm` owner serves and an invoice the `billing`
 * owner serves, each as the remote resource's identifier. Its source campaign is the same
 * campaign under a second relation. Its agent is local.
 */
final class Lead
{
    public ?RemoteResourceObject $sourceCampaign;

    public function __construct(
        public string $id = '',
        public string $name = '',
        public ?RemoteResourceObject $campaign = null,
        public ?RemoteResourceObject $invoice = null,
        public ?Agent $agent = null,
    ) {
        $this->sourceCampaign = $campaign;
    }

    public function getAgent(): ?Agent
    {
        SlowLocalWork::run();

        return $this->agent;
    }
}
