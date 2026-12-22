<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\Sort\QueryKeysetSortInterface;

/**
 * A **self-applying** Doctrine sort: it builds the DQL expression its rows are ordered by,
 * so it needs no {@see DoctrineSortArmInterface} service to run, and a cursor page can
 * order by it without a per-row value of its own.
 *
 * The {@see DoctrineSortHandler} asks it for its expression before the arm registry, and
 * orders both kinds of page by that one expression, so they can't drift apart. An offset
 * page selects a non-path expression `AS HIDDEN` and orders by it with null as the largest
 * value, the same two-part `ORDER BY` a cursor page uses. A cursor page runs it through
 * {@see DoctrineKeyset}, which reads each boundary row's value back from the query, so
 * {@see KeysetExpression::$valueFromQuery} is always on. Windowed includes and pivot
 * pages select it like a column.
 *
 *     final readonly class TrackCount implements OrdersQueryBuilder
 *     {
 *         public function key(): string { return 'trackCount'; }
 *
 *         public function orderExpression(QueryBuilder $query, string $alias, string $name): KeysetExpression
 *         {
 *             return KeysetExpression::repeatable(
 *                 static fn(string $suffix): string => \sprintf(
 *                     '(SELECT COUNT(%1$s) FROM %2$s %1$s WHERE %1$s.album = %3$s)',
 *                     $name . '_t' . $suffix,
 *                     Track::class,
 *                     $alias,
 *                 ),
 *                 Types::INTEGER,
 *             );
 *         }
 *     }
 *
 * `$name` is unique within the query: prefix every identification variable and parameter
 * the expression declares with it, such as `{$name}_t` and `:{$name}_now`. The handler can
 * write the expression in several places of one query, the `SELECT`, the null test, the
 * `ORDER BY` and a cursor page's `WHERE`, and DQL refuses an identification variable
 * declared twice. So an expression that declares one, such as a subquery's `FROM`, is
 * built with {@see KeysetExpression::repeatable()}, adding the suffix it receives to each
 * variable. A parameter can be referenced from every place, so it binds once.
 *
 * It's Doctrine-only. Core's in-memory sort handler refuses it with a `500`
 * `UnsupportedSort`, and `cache:warmup` warns about a type that declares it but is
 * served by another provider.
 */
interface OrdersQueryBuilder extends QueryKeysetSortInterface
{
    /**
     * The expression this sort orders `$alias`'s rows by, adding to `$query` any join or
     * parameter it needs, named after `$name`. Called once per query.
     */
    public function orderExpression(QueryBuilder $query, string $alias, string $name): KeysetExpression;
}
