<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Teams served in memory but declaring Doctrine-only sorts and a Doctrine-only filter, on
 * the type and on an identified relation whose link rows are sorted in memory.
 */
#[AsJsonApiResource(readOnly: true)]
final class QueryOrderedInMemoryTeamResource extends BaseTeamResource
{
    public function fields(): array
    {
        return [
            ...parent::fields(),
            MorphToMany::make('rivals', ['teams', 'leagues'])
                ->identifiedBy(static fn(): array => [])
                ->withFilters(new PivotSelfAppliedFilter())
                ->withoutRelatedEndpoint()
                ->readOnly(),
        ];
    }

    public function sorts(): array
    {
        return [new QueryTeamSort('topScore'), new QueryTeamSort('tier'), new QueryTeamSort('points')];
    }

    public function filters(): array
    {
        return [new SelfAppliedTeamFilter()];
    }
}
