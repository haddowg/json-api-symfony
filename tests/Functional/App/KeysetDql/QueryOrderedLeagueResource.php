<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\BelongsToManyBuilder;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * The league with {@see QueryTeamSort} orders, and two numbered relations by points
 * descending: through the join table and through the association entity.
 */
#[AsJsonApiResource(entity: LeagueEntity::class, readOnly: true)]
final class QueryOrderedLeagueResource extends BaseLeagueResource
{
    public function fields(): array
    {
        return [
            ...parent::fields(),
            BelongsToMany::make('pointedTeams', 'teams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('points'), true))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
            BelongsToMany::make('pointedSlots', 'teams')
                ->storedAs('teams')
                ->through(LeagueTeamEntity::class)
                ->fields(Integer::make('slot')->build())
                ->defaultSort(new SortDirective(new QueryTeamSort('points'), true))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
        ];
    }

    protected function pivot(BelongsToManyBuilder $relation): BelongsToManyBuilder
    {
        return $relation->through(LeagueTeamEntity::class);
    }

    protected function teamSort(string $key): SortInterface
    {
        return new QueryTeamSort($key);
    }
}
