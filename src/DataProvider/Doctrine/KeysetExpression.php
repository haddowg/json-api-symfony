<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

/**
 * What a {@see DoctrineKeysetSortArmInterface} hands {@see DoctrineKeyset} for one
 * custom sort level of a cursor page, or an {@see OrdersQueryBuilder} sort hands the
 * handler for any page: the DQL expression the level orders and compares by, and the
 * DBAL type its cursor boundary value binds with.
 *
 * The expression is any scalar DQL: a field path (`value_cap.amount`), a function call
 * (`CAST_INTEGER(value_cap.value)`, with the function registered by the application),
 * `CASE`, `COALESCE`, `NULLIF`, arithmetic or a subquery in parentheses. Anything but a
 * field path is selected `AS HIDDEN` and ordered by its result variable. It can't be an
 * aggregate of the query's own rows, since the keyset compares it in `WHERE`. A row the
 * expression yields null for sorts as the largest value, as a null column does.
 *
 * The cursor carries the sort's `keysetValue()` for the boundary row. With
 * `$valueFromQuery` it carries the value the query selected for that row instead, so a
 * value PHP can't compute from the entity, such as a subquery's count, still pages. The
 * selected value is converted with `$type` when one is given.
 *
 * The boundary value arrives in its cursor token form. With `$type` null it binds as
 * is. A date or date-time `$type` parses the token's RFC 3339 string back to the
 * date class that type converts, and a naive `datetime`/`datetime_immutable` type
 * also moves it into PHP's default timezone, the zone Doctrine reads such a column
 * in. Any other type binds the token value with that type.
 *
 * @property-read string $dql the expression the level orders and compares by
 */
final class KeysetExpression
{
    /**
     * Null until first read for a {@see repeatable()} expression, so a query that writes
     * it only through {@see dqlFor()} never runs the unsuffixed build or binds what it binds.
     */
    private ?string $built;

    /**
     * @param string  $dql            the expression the level orders and compares by
     * @param ?string $type           the DBAL type name the boundary value binds with, `null` to let Doctrine infer it
     * @param bool    $valueFromQuery whether the cursor reads the boundary row's value from the query rather than the sort's `keysetValue()`
     * @param ?\Closure(string): string $rebuild builds the expression again with its identification variables suffixed, see {@see repeatable()}
     */
    public function __construct(
        string $dql,
        public readonly ?string $type = null,
        public readonly bool $valueFromQuery = false,
        private readonly ?\Closure $rebuild = null,
    ) {
        $this->built = $dql;
    }

    /**
     * An expression that declares its own identification variables, such as a subquery's
     * `FROM Member m`. DQL refuses a variable declared twice in one query, and the keyset
     * writes the expression in several places, so `$dql` builds it for each with a suffix
     * to add to every variable it declares. A query only runs it for the places it writes.
     *
     * @param \Closure(string $suffix): string $dql
     */
    public static function repeatable(\Closure $dql, ?string $type = null, bool $valueFromQuery = false): self
    {
        $expression = new self('', $type, $valueFromQuery, $dql);
        $expression->built = null;

        return $expression;
    }

    /**
     * This expression with the cursor reading its value from the query, as an
     * {@see OrdersQueryBuilder}'s always does.
     *
     * @internal
     */
    public function readFromQuery(): self
    {
        $expression = new self('', $this->type, true, $this->rebuild);
        $expression->built = $this->built;

        return $expression;
    }

    /**
     * Whether the expression is built afresh for each place, which a field path never is.
     *
     * @internal
     */
    public function isRepeatable(): bool
    {
        return $this->rebuild !== null;
    }

    /**
     * The expression for its `$use`th place in a query.
     */
    public function dqlFor(int $use): string
    {
        return $this->rebuild !== null ? ($this->rebuild)('_' . $use) : $this->dql();
    }

    public function __get(string $name): string
    {
        if ($name !== 'dql') {
            throw new \LogicException(\sprintf('Undefined property %s::$%s.', self::class, $name));
        }

        return $this->dql();
    }

    public function __isset(string $name): bool
    {
        return $name === 'dql';
    }

    public function __set(string $name, mixed $value): never
    {
        throw new \LogicException(\sprintf('Cannot modify %s::$%s.', self::class, $name));
    }

    private function dql(): string
    {
        if ($this->built === null && $this->rebuild !== null) {
            $this->built = ($this->rebuild)('');
        }

        return $this->built ?? '';
    }
}
