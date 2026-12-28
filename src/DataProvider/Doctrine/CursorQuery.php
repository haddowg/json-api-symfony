<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Exception\CursorStale;

/**
 * Runs a page read after a cursor, whose values a client can forge. A strict engine refuses to
 * compare a value of another kind with a column, such as a text with PostgreSQL's integer.
 *
 * @internal
 */
final class CursorQuery
{
    /**
     * MySQL's error for a text that is no date compared with a date column, which has no SQLSTATE
     * of its own.
     */
    private const int MYSQL_WRONG_VALUE = 1525;

    /**
     * What `$read` returns. When the database refuses a value and the same page without the cursor,
     * which `$unbounded` builds, reads well, the cursor is at fault.
     *
     * @template T
     *
     * @param \Closure(): T            $read
     * @param \Closure(): QueryBuilder $unbounded
     * @param string                   $parameter the query parameter the cursor came in
     *
     * @return T
     *
     * @throws CursorStale
     */
    public static function run(\Closure $read, \Closure $unbounded, string $parameter): mixed
    {
        try {
            return $read();
        } catch (DriverException $refused) {
            if (!self::refusesValue($refused)) {
                throw $refused;
            }
            try {
                $unbounded()->setMaxResults(1)->getQuery()->getScalarResult();
            } catch (\Throwable) {
                throw $refused;
            }

            throw new CursorStale($parameter);
        }
    }

    /**
     * Whether the database refused a value in the query rather than the query itself: SQLSTATE
     * class 22, a data exception.
     */
    public static function refusesValue(DriverException $exception): bool
    {
        return \str_starts_with($exception->getSQLState() ?? '', '22') || $exception->getCode() === self::MYSQL_WRONG_VALUE;
    }
}
