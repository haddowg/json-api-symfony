<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany;

use haddowg\JsonApi\Resource\Filter\FilterInterface;

/**
 * The advertiser the options are offered to: it compares no column of an option, so only
 * the closure knows what it means.
 */
final readonly class MtmAdvertiserFilter implements FilterInterface
{
    public function key(): string
    {
        return 'advertiser';
    }

    public function constraints(): array
    {
        return [];
    }
}
