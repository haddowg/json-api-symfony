<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\AppliesToQueryBuilder;

/**
 * A Doctrine-only filter declared on a type the in-memory provider serves.
 */
final readonly class SelfAppliedTeamFilter implements AppliesToQueryBuilder
{
    public function key(): string
    {
        return 'named';
    }

    public function constraints(): array
    {
        return [];
    }

    public function applyToQueryBuilder(QueryBuilder $query, mixed $value, string $alias): void
    {
        $query->andWhere(\sprintf('%s.name = :team_named', $alias))->setParameter('team_named', $value);
    }
}
