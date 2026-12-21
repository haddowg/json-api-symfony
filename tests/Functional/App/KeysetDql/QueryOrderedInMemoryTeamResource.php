<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Teams served in memory but declaring Doctrine-only sorts and a Doctrine-only filter.
 */
#[AsJsonApiResource(readOnly: true)]
final class QueryOrderedInMemoryTeamResource extends BaseTeamResource
{
    public function sorts(): array
    {
        return [new QueryTeamSort('topScore'), new QueryTeamSort('tier'), new QueryTeamSort('points')];
    }

    public function filters(): array
    {
        return [new SelfAppliedTeamFilter()];
    }
}
