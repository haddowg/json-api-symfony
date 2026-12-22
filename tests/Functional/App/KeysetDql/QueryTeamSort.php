<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\KeysetExpression;
use haddowg\JsonApiBundle\DataProvider\Doctrine\OrdersQueryBuilder;

/**
 * The team sorts of {@see TeamSort} as self-applying Doctrine sorts, with no arm: a
 * subquery declaring its own variable, a bare `CASE` and a bare `COALESCE`. Two more show
 * the other shapes: `label` is a plain field path, and `strong` binds a parameter.
 */
final readonly class QueryTeamSort implements OrdersQueryBuilder
{
    public function __construct(public string $key) {}

    public function key(): string
    {
        return $this->key;
    }

    public function orderExpression(QueryBuilder $query, string $alias, string $name): KeysetExpression
    {
        if ($this->key === 'strong') {
            $query->setParameter($name . '_floor', 8);

            return new KeysetExpression(\sprintf('CASE WHEN COALESCE(%1$s.bonus, %1$s.base) >= :%2$s_floor THEN 1 ELSE 0 END', $alias, $name), Types::INTEGER);
        }

        if ($this->key === 'scopedTop') {
            return KeysetExpression::repeatable(
                static function (string $suffix) use ($query, $name, $alias): string {
                    $query->setParameter($name . '_m' . $suffix . '_min', 0);

                    return \sprintf('(SELECT MAX(%1$s.score) FROM %2$s %1$s WHERE %1$s.team = %3$s AND %1$s.score >= :%1$s_min)', $name . '_m' . $suffix, MemberEntity::class, $alias);
                },
                Types::INTEGER,
            );
        }

        return match ($this->key) {
            'topScore' => KeysetExpression::repeatable(
                static fn(string $suffix): string => \sprintf('(SELECT MAX(%1$s.score) FROM %2$s %1$s WHERE %1$s.team = %3$s)', $name . '_m' . $suffix, MemberEntity::class, $alias),
                Types::INTEGER,
            ),
            // DQL 2 has no NULL literal in a CASE, so NULLIF(1, 1) stands in for one.
            'tier' => new KeysetExpression(\sprintf('CASE WHEN %1$s.base >= 10 THEN 2 WHEN %1$s.base < 10 THEN 1 ELSE NULLIF(1, 1) END', $alias), Types::INTEGER),
            'label' => new KeysetExpression($alias . '.name'),
            default => new KeysetExpression(\sprintf('COALESCE(%1$s.bonus, %1$s.base)', $alias), Types::INTEGER),
        };
    }
}
