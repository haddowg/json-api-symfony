<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\Filter\TargetsColumn;
use haddowg\JsonApiBundle\DataProvider\Doctrine\AppliesToQueryBuilder;

/**
 * A Doctrine-only filter on a link row's column, declared on an identified relation whose
 * link rows are filtered in memory.
 */
final readonly class PivotSelfAppliedFilter implements AppliesToQueryBuilder, TargetsColumn
{
    public function key(): string
    {
        return 'noted';
    }

    public function targetColumn(): string
    {
        return 'pivot.note';
    }

    public function constraints(): array
    {
        return [];
    }

    public function applyToQueryBuilder(QueryBuilder $query, mixed $value, string $alias): void
    {
        $query->andWhere(\sprintf('%s.note = :rival_noted', $alias))->setParameter('rival_noted', $value);
    }
}
