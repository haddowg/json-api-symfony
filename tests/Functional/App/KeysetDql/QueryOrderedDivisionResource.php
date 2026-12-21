<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

#[AsJsonApiResource(entity: DivisionEntity::class, readOnly: true)]
final class QueryOrderedDivisionResource extends BaseDivisionResource
{
    public function fields(): array
    {
        return [
            ...parent::fields(),
            HasMany::make('countedTeams', 'teams')->storedAs('teams')->paginate(PagePaginator::make()->withDefaultPerPage(2)->withCount()),
        ];
    }

    protected function teamSort(string $key): SortInterface
    {
        return new QueryTeamSort($key);
    }
}
