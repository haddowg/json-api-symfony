<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\StaticAnalysis;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiBundle\DataProvider\Doctrine\KeysetExpression;
use haddowg\JsonApiBundle\DataProvider\Doctrine\OrdersQueryBuilder;

/**
 * Never executed. phpstan-hooks.neon analyses it with PHPStan's default settings, as an
 * application would, so a self-applying sort can't be implemented as documented without
 * the `composer phpstan` run failing.
 */
final readonly class OrdersQueryBuilderTypes implements OrdersQueryBuilder
{
    public function __construct(private string $key = 'trackCount') {}

    public function key(): string
    {
        return $this->key;
    }

    public function orderExpression(QueryBuilder $query, string $alias, string $name): KeysetExpression
    {
        $query->setParameter($name . '_since', new \DateTimeImmutable('2020-01-01'), Types::DATETIME_IMMUTABLE);

        return KeysetExpression::repeatable(
            static fn(string $suffix): string => \sprintf(
                '(SELECT COUNT(%1$s) FROM %2$s %1$s WHERE %1$s.parent = %3$s AND %1$s.createdAt >= :%4$s_since)',
                $name . '_t' . $suffix,
                HookAlbumTrack::class,
                $alias,
                $name,
            ),
            Types::INTEGER,
        );
    }

    /**
     * A resource declaring it, and ordering by it by default.
     */
    public static function resource(): AbstractResource
    {
        return new class extends AbstractResource {
            public static string $type = 'albums';

            public function fields(): array
            {
                return [Id::make()];
            }

            public function sorts(): array
            {
                return [new OrdersQueryBuilderTypes()];
            }

            public function defaultSort(): array
            {
                return [new SortDirective(new OrdersQueryBuilderTypes(), true)];
            }
        };
    }
}
