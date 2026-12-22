<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * The teams, ordered by {@see QueryTeamSort} with no sort arm registered.
 */
#[AsJsonApiResource(entity: TeamEntity::class, readOnly: true)]
final class QueryOrderedTeamResource extends BaseTeamResource
{
    public function sorts(): array
    {
        return [new QueryTeamSort('topScore'), new QueryTeamSort('tier'), new QueryTeamSort('points'), new QueryTeamSort('label'), new QueryTeamSort('strong'), new QueryTeamSort('scopedTop')];
    }
}
