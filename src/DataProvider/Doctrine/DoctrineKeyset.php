<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateImmutableType;
use Doctrine\DBAL\Types\DateIntervalType;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\DateTimeType;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\DBAL\Types\DateType;
use Doctrine\DBAL\Types\TimeImmutableType;
use Doctrine\DBAL\Types\TimeType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\Keyset\CursorTokenMinter;
use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Exception\CursorStale;
use haddowg\JsonApi\Pagination\CursorBoundary;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Resource\DateTimeParser;
use haddowg\JsonApi\Resource\Sort\UnsupportedSort;

/**
 * Builds the Doctrine push-down for a cursor (keyset) page — the forced
 * NULL=largest `ORDER BY` and the IS-NULL-branched lexicographic keyset `WHERE`
 * — matching the in-memory witness ({@see \haddowg\JsonApi\Collection\Keyset\InMemoryKeyset})
 * byte-for-byte.
 *
 * The order is forced as a PORTABLE NULL=largest (ADR 0032; NOT `NULLS LAST`,
 * which MySQL/SQLite lack): each column emits a leading `CASE WHEN c IS NULL THEN 1
 * ELSE 0 END` boolean term then the column, both in the column's direction — so
 * ascending puts non-nulls (0) before nulls (1) and descending reverses, every
 * engine ordering the 0/1 identically. The keyset `WHERE` is the lexicographic
 * indicator of "strictly after the boundary under that order": an `orX` over
 * levels, each level pinning the higher-significance columns to the boundary
 * (null-aware `IS NULL` equality) and requiring column i to be strictly after on
 * its own — the four AFTER cases. The final (PK) level is the plain `id >/< :v`
 * tiebreak (the PK is never null), so two rows tied on every sort column are
 * still totally ordered.
 *
 * Date/UUID boundary values are bound with the column's DBAL type (from
 * {@see ClassMetadata::getTypeOfField()}) so the comparison is type-correct, not
 * a lexical string compare against a datetime/binary column. Each boundary value
 * binds a FRESH placeholder per occurrence (it repeats across OR branches) in a
 * `jsonapi_cursor_N` space distinct from the filter handler's.
 *
 * A keyset column normally lives on the ROOT alias (the fetched entity). The
 * pivot related-collection cursor walks a keyset that can span TWO aliases —
 * the far entity at the root plus the association entity joined as `pivot` —
 * so a column-keyed `$aliasOfColumn` map (derived from the criteria's `aliasOf`
 * routing at SQL-build time, since a {@see KeysetColumn} deliberately carries
 * only column + direction) routes each column to its alias, and
 * `$metadataOfAlias` supplies that alias's entity metadata so the boundary
 * value still binds with the RIGHT DBAL type. Both default empty, so every
 * non-pivot keyset is byte-identical to before.
 *
 * A level ordered by a custom sort (a {@see KeysetColumn} carrying a `$sort`) has no
 * column. Its expression and boundary type come from the sort itself when it is an
 * {@see OrdersQueryBuilder}, or else from its {@see DoctrineKeysetSortArmInterface},
 * through `$sorts`, and the level is
 * otherwise built exactly as a column's: the same NULL=largest terms, the same four
 * AFTER cases and the same equality prefix.
 *
 * Only a field path can sit everywhere a column does in DQL. Any other expression, such
 * as a subquery, `CASE`, `COALESCE` or arithmetic, is selected `AS HIDDEN` with its null
 * flag and ordered by those result variables, and its null tests compare it with itself,
 * which only a null fails, since DQL accepts `IS NULL` after little more than a path or a
 * function call. An expression that reads its cursor value from the query is selected
 * as a visible column, which {@see mint()} reads off each row.
 */
final class DoctrineKeyset
{
    private const string PATH = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/';

    private int $bindCount = 0;

    private int $uses = 0;

    /**
     * @var array<string, KeysetExpression> each custom sort level's expression, by sort key
     */
    private array $expressions = [];

    /**
     * @var array<string, array{string, string}> each selected custom level's value and null-flag result variables, by sort key
     */
    private array $selects = [];

    /**
     * @var array<string, string> each level's cursor value result variable, by column
     */
    private array $cursorValues = [];

    private ?EntityManagerInterface $entityManager = null;

    /** The query parameter the boundary came in, for an error. */
    private string $parameter = 'page[after]';

    private readonly NaiveDateTimeStorage $dates;

    /**
     * @param ClassMetadata<object>                 $metadata        the root entity's metadata (column → DBAL type)
     * @param array<string, string>                 $aliasOfColumn   keyset column → non-root query alias; an absent column resolves to the root alias
     * @param array<string, ClassMetadata<object>>  $metadataOfAlias non-root alias → its entity's metadata (for typed boundary binds)
     * @param ?DoctrineSortHandler                  $sorts           supplies a custom sort level's expression through its keyset arm
     * @param ?DoctrineIdentifiers                  $ids             binds an association id's boundary through the target id's type
     */
    public function __construct(
        private readonly ClassMetadata $metadata,
        private readonly string $rootAlias,
        private readonly array $aliasOfColumn = [],
        private readonly array $metadataOfAlias = [],
        private readonly ?DoctrineSortHandler $sorts = null,
        private readonly ?DoctrineIdentifiers $ids = null,
    ) {
        $this->dates = new NaiveDateTimeStorage();
    }

    /**
     * Emits the forced NULL=largest `ORDER BY` for `$columns` onto `$builder`.
     * Per column a leading `CASE WHEN <c> IS NULL THEN 1 ELSE 0 END` term then the
     * column, both in the column's direction. (A bare `(c IS NULL)` is not a legal
     * DQL `ORDER BY` scalar on every platform; the `CASE` form orders identically.)
     *
     * @param list<KeysetColumn> $columns
     */
    public function orderBy(QueryBuilder $builder, array $columns): void
    {
        foreach ($columns as $column) {
            $direction = $column->descending ? 'DESC' : 'ASC';
            $path = $this->expression($builder, $column);
            if ($path === null || ($column->sort !== null && (!self::isPath($path) || $this->expressions[$column->column]->valueFromQuery))) {
                [$value, $null] = $this->select($builder, $column);
                $builder->addOrderBy($null, $direction);
                $builder->addOrderBy($value, $direction);

                continue;
            }

            $builder->addOrderBy(\sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END', $path), $direction);
            $builder->addOrderBy($path, $direction);
        }
    }

    /**
     * The result variable each custom level reading its cursor value from the query is
     * selected under, by sort key, once {@see orderBy()} has run. A query with any
     * returns mixed rows, the entity at index 0.
     *
     * @return array<string, string>
     */
    private function selectedValues(): array
    {
        $selected = [];
        foreach ($this->selects as $column => [$value]) {
            if ($this->expressions[$column]->valueFromQuery) {
                $selected[$column] = $value;
            }
        }

        return $selected;
    }

    /**
     * Selects the value of every level of `$columns` on `$builder` as a visible result
     * variable, once each, so a cursor mints from the query's own rows: the values the rows
     * were ordered by, whether or not their entities still load. A level whose value the
     * query already selects keeps that result variable. Call after {@see orderBy()}.
     *
     * @param list<KeysetColumn> $columns
     */
    public function selectCursorValues(QueryBuilder $builder, array $columns): void
    {
        $this->entityManager ??= $builder->getEntityManager();
        foreach ($columns as $column) {
            if (isset($this->cursorValues[$column->column])) {
                continue;
            }

            $selected = $this->selectedValues()[$column->column] ?? null;
            if ($selected === null) {
                $selected = 'jsonapi_cursor_' . \count($this->cursorValues);
                $builder->addSelect(\sprintf('%s AS %s', $column->sort !== null ? $this->use($builder, $column) : $this->path($column->column), $selected));
            }
            $this->cursorValues[$column->column] = $selected;
        }
    }

    /**
     * The result variable a window selects the value of the keyset level at `$position`
     * under, for its `ROW_NUMBER` to order by and its cursors to mint from.
     */
    public static function windowAlias(int $position): string
    {
        return \sprintf('jsonapi_sort_%d', $position);
    }

    /**
     * Mints the cursors of a page from its rows, in natural forward order, each level's
     * value read off the row: under the result variable {@see selectCursorValues()}
     * selected it as, or with `$windowed` under its {@see windowAlias()}. A row whose
     * entity didn't load still mints, from the values it was ordered by. The result's items
     * are the rows; the caller builds its page from the cursors and flags.
     *
     * @param list<KeysetColumn>             $columns
     * @param list<array<int|string, mixed>> $rows
     *
     * @return CursorCollectionResult<object>
     */
    public function mint(CursorTokenMinter $minter, CursorWindow $window, array $columns, array $rows, bool $hasSurplus, bool $windowed = false, ?int $total = null): CursorCollectionResult
    {
        $aliasOf = [];
        foreach ($columns as $position => $column) {
            $aliasOf[$column->column] = $windowed ? self::windowAlias($position) : ($this->cursorValues[$column->column] ?? null);
        }

        return $minter->mint(
            $window,
            // A custom level reads the value the query selected, not one off the entity.
            \array_map(static fn(KeysetColumn $c): KeysetColumn => new KeysetColumn($c->column, $c->descending), $columns),
            \array_map(static fn(array $row): \ArrayObject => new \ArrayObject($row), $rows),
            $hasSurplus,
            function (object $row, string $column) use ($aliasOf): string|int|float|bool|null {
                \assert($row instanceof \ArrayObject);
                $alias = $aliasOf[$column] ?? throw new \LogicException(\sprintf('The keyset level "%s" does not select its cursor value.', $column));

                return $this->readAs($row, $column, $alias);
            },
            $total,
        );
    }

    /**
     * The cursor value of the level `$column` read from `$row` under the result variable
     * `$alias`: a custom level's converted with its expression's DBAL type when it declares
     * one, a column's in the form its entity field holds it.
     *
     * @param array<mixed>|\ArrayAccess<mixed, mixed> $row
     */
    private function readAs(array|\ArrayAccess $row, string $column, string $alias): string|int|float|bool|null
    {
        $value = $row[$alias] ?? null;
        if ($value === null) {
            return null;
        }

        $type = $this->typeOf($column);
        $held = $type === null ? null : $this->heldValue($type, $value);
        if ($held !== null) {
            return $held;
        }

        if (isset($this->expressions[$column])) {
            $type = $this->expressions[$column]->type;
            if ($type !== null && !\is_object($value) && $this->entityManager !== null && Type::hasType($type)) {
                $value = Type::getType($type)->convertToPHPValue($value, $this->entityManager->getConnection()->getDatabasePlatform());
            }
        } elseif ($this->ids !== null) {
            $metadata = $this->metadataFor($column);
            $value = self::isAssociationId($metadata, $column)
                ? $this->ids->toPhp($metadata, $value)
                : $this->ids->fieldToPhp($metadata, $column, $value);
        }

        // The text the column holds and orders by.
        return CursorTokenMinter::coerce($value instanceof \DateInterval ? $value->format(DateIntervalType::FORMAT) : $value);
    }

    /**
     * The name of the DBAL type of the level `$column`, `null` for one with none or read through an
     * association's id.
     */
    private function typeOf(string $column): ?string
    {
        if (isset($this->expressions[$column])) {
            $type = $this->expressions[$column]->type;
        } else {
            $metadata = $this->metadataFor($column);
            $type = $metadata->hasField($column) ? $metadata->getTypeOfField($column) : null;
        }

        return $type !== null && Type::hasType($type) ? $type : null;
    }

    /**
     * What the column holds for `$value`, a value its type `$type` reads as an object or an
     * array, which has no one form a cursor could carry instead: its text, if it has any, may
     * not be what the database orders by. `null` for any other value, a date or an interval,
     * which have forms of their own, and for a type that holds raw bytes, such as a binary
     * uuid, which a cursor can't carry.
     */
    private function heldValue(string $name, mixed $value): string|int|float|bool|null
    {
        if ($this->ids === null || $value === null) {
            return null;
        }

        $type = Type::getType($name);
        $platform = $this->ids->platform();
        try {
            $php = \is_scalar($value) ? $type->convertToPHPValue($value, $platform) : $value;
            if (!$this->isOpaque($php, $name) || self::holdsBytes($type, $platform)) {
                return null;
            }
            $held = \is_scalar($value) ? $value : $type->convertToDatabaseValue($value, $platform);
        } catch (\Throwable) {
            return null;
        }
        $held = $held instanceof \Stringable ? (string) $held : $held;

        return \is_scalar($held) && (!\is_string($held) || \mb_check_encoding($held, 'UTF-8')) ? $held : null;
    }

    /**
     * Whether `$php`, a value of the DBAL type `$name`, is an object or an array with no form
     * of its own in a cursor, as a date and an interval have.
     */
    private function isOpaque(mixed $php, string $name): bool
    {
        return match (true) {
            $php instanceof \DateTimeInterface => !$this->isDateType($name),
            $php instanceof \DateInterval => !self::isInterval($name),
            default => \is_array($php) || \is_object($php),
        };
    }

    private static function holdsBytes(Type $type, AbstractPlatform $platform): bool
    {
        return $type->getBindingType() === ParameterType::BINARY
            || $type->getBindingType() === ParameterType::LARGE_OBJECT
            || \preg_match('/binary|blob|bytea/i', $type->getSQLDeclaration(['length' => 255], $platform)) === 1;
    }

    /**
     * Binds the boundary value `$value` for a type that reads its column as an object or an
     * array, or returns false for any other type. The value is what the column holds
     * ({@see heldValue()}), so it is read first rather than converted a second time. An
     * earlier cursor may hold another form, which binds as whatever the type makes of it.
     *
     * @throws CursorStale when the type can't read the value at all
     */
    private function bindHeld(QueryBuilder $builder, string $placeholder, ?string $name, mixed $value): bool
    {
        if ($name === null || $this->ids === null) {
            return false;
        }

        $type = Type::getType($name);
        $platform = $this->ids->platform();
        try {
            $php = $type->convertToPHPValue($value, $platform);
        } catch (\Throwable) {
            // A date or an interval is carried in a form its type may not read.
            if ($this->isDateType($name) || self::isInterval($name)) {
                return false;
            }
            $php = null;
        }
        if ($php !== null && !$this->isOpaque($php, $name)) {
            return false;
        }

        if ($php === null) {
            $value = DoctrineIdentifiers::databaseForm($type, $platform, $value);
        } elseif (!\is_array($php)) {
            // An object is written back, since an earlier cursor may hold its text.
            $value = DoctrineIdentifiers::databaseForm($type, $platform, $php);
        }
        if (!\is_scalar($value)) {
            throw new CursorStale($this->parameter);
        }
        $builder->setParameter($placeholder, $value, $type->getBindingType());

        return true;
    }

    /**
     * Selects a custom level's expression and its null flag, once per query, and returns
     * their result variables. The value is hidden unless the cursor reads it.
     *
     * @return array{string, string}
     */
    private function select(QueryBuilder $builder, KeysetColumn $column): array
    {
        if (isset($this->selects[$column->column])) {
            return $this->selects[$column->column];
        }

        $value = 'jsonapi_keyset_' . \count($this->selects);
        $null = $value . '_null';
        $this->entityManager ??= $builder->getEntityManager();
        $builder->addSelect(\sprintf('%s AS %s%s', $this->use($builder, $column), $this->expressions[$column->column]->valueFromQuery ? '' : 'HIDDEN ', $value));
        $builder->addSelect(\sprintf('CASE WHEN %s THEN 0 ELSE 1 END AS HIDDEN %s', $this->isNotNull($builder, $column), $null));

        return $this->selects[$column->column] = [$value, $null];
    }

    private static function isPath(?string $dql): bool
    {
        if ($dql === null) {
            return false;
        }

        return \preg_match(self::PATH, $dql) === 1;
    }

    /**
     * A test that a level's value is null DQL accepts for any scalar expression: a
     * non-path expression equals itself unless it is null.
     */
    private function isNull(QueryBuilder $builder, KeysetColumn $column): string
    {
        $dql = $this->expression($builder, $column);

        return self::isPath($dql)
            ? \sprintf('%s IS NULL', $dql)
            : \sprintf('CASE WHEN %s = %s THEN 0 ELSE 1 END = 1', $this->use($builder, $column), $this->use($builder, $column));
    }

    private function isNotNull(QueryBuilder $builder, KeysetColumn $column): string
    {
        $dql = $this->expression($builder, $column);

        return self::isPath($dql)
            ? \sprintf('%s IS NOT NULL', $dql)
            : \sprintf('%s = %s', $this->use($builder, $column), $this->use($builder, $column));
    }

    /**
     * Applies the keyset `WHERE` for "strictly after `$boundary` under the order of
     * `$columns`" onto `$builder` (the boundary's values are bound with their
     * columns' DBAL types). A no-op when there is no boundary (the first page). `$parameter`
     * is the query parameter the boundary came in.
     *
     * @param list<KeysetColumn> $columns
     */
    public function applyAfter(QueryBuilder $builder, CursorBoundary $boundary, array $columns, string $parameter = 'page[after]'): void
    {
        $this->parameter = $parameter;
        $orParts = [];

        foreach ($columns as $level => $column) {
            // Column i is strictly after the boundary on its own (the four cases).
            // Resolve this BEFORE binding the EQ prefix: the asc + null boundary
            // degenerate drops the whole level, and the prefix's bound parameters
            // would otherwise be orphaned (bound but referenced nowhere in the DQL,
            // which Doctrine rejects with "Too many parameters").
            $after = $this->after($builder, $column, $boundary->values[$column->column] ?? null);
            if ($after === null) {
                // asc + null boundary contributes 1=0: this level matches nothing
                // by its own after-term. Skip it entirely (an empty andX over only
                // the prefix would wrongly match the equality-only rows).
                continue;
            }

            $andParts = [];

            // The equality prefix: every higher-significance column equals the
            // boundary (a null boundary value → IS NULL, never `= null`).
            for ($i = 0; $i < $level; $i++) {
                $higher = $columns[$i];
                $andParts[] = $this->equals($builder, $higher, $boundary->values[$higher->column] ?? null);
            }

            $andParts[] = $after;

            $orParts[] = \count($andParts) === 1 ? $andParts[0] : (string) $builder->expr()->andX(...$andParts);
        }

        if ($orParts === []) {
            // Every level was the asc+null degenerate (1=0): no row is strictly
            // after this boundary. Match nothing.
            $builder->andWhere('1 = 0');

            return;
        }

        $builder->andWhere($builder->expr()->orX(...$orParts));
    }

    /**
     * The null-aware equality predicate for the keyset's EQ prefix: a null
     * boundary value is `IS NULL` (never `= :v`, which is UNKNOWN and would drop
     * the row); a non-null value binds a typed placeholder.
     */
    private function equals(QueryBuilder $builder, KeysetColumn $column, mixed $value): string
    {
        if ($value === null) {
            return $this->isNull($builder, $column);
        }

        $placeholder = $this->bind($builder, $column, $value);

        return \sprintf('%s = :%s', $this->use($builder, $column), $placeholder);
    }

    /**
     * The "strictly after the boundary on this column alone" predicate under the
     * forced NULL=largest order for the column's direction — the four AFTER cases.
     * Returns `null` for the asc + null-boundary degenerate (1=0), which the
     * caller drops from the OR.
     */
    private function after(QueryBuilder $builder, KeysetColumn $column, mixed $value): ?string
    {
        if (!$column->descending) {
            if ($value === null) {
                // A null is the maximal asc element: nothing is strictly after it
                // on this column alone (the tie is carried by later levels' IS NULL
                // prefix). Drop this level.
                return null;
            }

            // Non-nulls greater than the boundary, plus ALL nulls (nulls follow).
            $placeholder = $this->bind($builder, $column, $value);

            return \sprintf('(%s > :%s OR %s)', $this->use($builder, $column), $placeholder, $this->isNull($builder, $column));
        }

        if ($value === null) {
            // A null is first in desc; after it come ALL non-nulls.
            return $this->isNotNull($builder, $column);
        }

        // Only smaller non-nulls follow (nulls are first in desc, already before).
        $placeholder = $this->bind($builder, $column, $value);

        return \sprintf('%s < :%s', $this->use($builder, $column), $placeholder);
    }

    /**
     * Binds `$value` for `$column` to a fresh `jsonapi_cursor_N` placeholder with
     * the column's DBAL type, so a date/UUID compares type-correctly (not a lexical
     * string compare against a datetime/binary column). Returns the placeholder name.
     *
     * The boundary value arrives as the JSON-safe WIRE form the codec carries (a
     * datetime is an ISO-8601 string, a uuid a string), but a typed DBAL parameter
     * converts a PHP value (`DateTimeImmutable`) to SQL — so the wire value is first
     * coerced back to the column's PHP form via the DBAL {@see Type::convertToPHPValue()}
     * before binding, then bound WITH the type so DBAL emits the type-correct literal.
     * A naive `datetime` boundary is deliberately left in the offset it was minted
     * with: it is the row's stored wall-clock time, which is what the column compares.
     *
     * A custom sort level binds with the type its {@see KeysetExpression} declares
     * instead. Its value came from the sort's `keysetValue()`, which may report a
     * date-time in any offset, so a naive date-time type also moves it into the
     * storage zone.
     */
    private function bind(QueryBuilder $builder, KeysetColumn $column, mixed $value): string
    {
        $placeholder = 'jsonapi_cursor_' . $this->bindCount++;

        if ($column->sort !== null) {
            $this->expression($builder, $column);
            $type = $this->expressions[$column->column]->type ?? null;
            if ($this->bindHeld($builder, $placeholder, $this->typeOf($column->column), $value)) {
                return $placeholder;
            }
            if ($type !== null) {
                $value = $this->dates->toStorage($this->toPhpValue($value, $type), $type);
            }
        } else {
            $metadata = $this->metadataFor($column->column);
            if ($this->ids !== null && self::isAssociationId($metadata, $column->column)) {
                $this->ids->bind($builder, $placeholder, $metadata, $value);

                return $placeholder;
            }
            $type = $metadata->hasField($column->column) ? $metadata->getTypeOfField($column->column) : null;
            if ($this->bindHeld($builder, $placeholder, $this->typeOf($column->column), $value)) {
                return $placeholder;
            }
            if ($type !== null) {
                $value = $this->toPhpValue($value, $type);
            }
        }

        // An interval's cursor value is the column's own text, which its type would refuse.
        $builder->setParameter($placeholder, $value, $type !== null && self::isInterval($type) ? null : $type);

        return $placeholder;
    }

    /**
     * Coerces the wire boundary value back to the PHP form the DBAL `$type`
     * converts to SQL. A datetime-family type's ISO-8601 wire string becomes the
     * date class that type converts, a `\DateTime` for a mutable type and a
     * `\DateTimeImmutable` for an immutable one, in the offset it was minted with
     * (a typed DBAL parameter converts a PHP value, not the wire string — binding
     * the raw string against a datetime column errors), so a boundary date compares
     * chronologically, not lexically. Every other type's value passes through
     * unchanged (an int/uuid string binds as-is); a string that does not parse as a
     * date is bound verbatim (the lenient fallback).
     */
    private function toPhpValue(mixed $value, string $type): mixed
    {
        if (!\is_string($value) || !$this->isDateType($type)) {
            return $value;
        }

        $parsed = DateTimeParser::tryParse($value);

        if ($parsed === null) {
            return $value;
        }

        $dbalType = Type::hasType($type) ? Type::getType($type) : null;

        // Immutable first: on DBAL 3 that type extends the mutable one.
        return match (true) {
            $dbalType instanceof TimeImmutableType => $parsed,
            $dbalType instanceof TimeType => \DateTime::createFromImmutable($parsed),
            default => $this->dates->asColumnClass($parsed, $type),
        };
    }

    /**
     * Whether `$type` is a datetime-family DBAL type whose typed binding needs a
     * PHP `DateTimeInterface` value (so the wire ISO-8601 string must be parsed).
     * Matched by class, or by name so a custom datetime type registered under a date-ish
     * name that extends none of them is covered.
     */
    private function isDateType(string $type): bool
    {
        $dbalType = Type::hasType($type) ? Type::getType($type) : null;

        return !$dbalType instanceof DateIntervalType && (
            \str_contains(\strtolower($type), 'date')
            || \str_contains(\strtolower($type), 'time')
            || $dbalType instanceof DateType
            || $dbalType instanceof DateImmutableType
            || $dbalType instanceof DateTimeType
            || $dbalType instanceof DateTimeImmutableType
            || $dbalType instanceof DateTimeTzType
            || $dbalType instanceof DateTimeTzImmutableType
            || $dbalType instanceof TimeType
            || $dbalType instanceof TimeImmutableType
        );
    }

    private static function isInterval(string $type): bool
    {
        return Type::hasType($type) && Type::getType($type) instanceof DateIntervalType;
    }

    /**
     * Selects the value a keyset column orders by on `$builder` as `$alias`, so a window
     * can order by the same value, which {@see mint()} then reads off each row with
     * `$windowed`.
     */
    public function selectAs(QueryBuilder $builder, KeysetColumn $column, string $alias): void
    {
        $builder->addSelect(\sprintf('%s AS %s', $this->use($builder, $column), $alias));
        if ($column->sort !== null) {
            $this->entityManager ??= $builder->getEntityManager();
            $this->selects[$column->column] = [$alias, ''];
        }
    }

    /**
     * The DQL a level orders and compares by: the column's path, or for a custom sort
     * level the expression its keyset arm supplies, asked for once per query. Null for an
     * expression built afresh for each place, which {@see use()} writes.
     */
    private function expression(QueryBuilder $builder, KeysetColumn $column): ?string
    {
        if ($column->sort === null) {
            return $this->path($column->column);
        }

        if ($this->sorts === null) {
            throw new UnsupportedSort($column->sort);
        }

        $expression = $this->expressions[$column->column] ??= $this->sorts->keysetExpression($column->sort, $builder, $this->rootAlias);

        return $expression->isRepeatable() ? null : $expression->dql;
    }

    /**
     * The level's expression for one more place in the query, built afresh when it
     * declares its own identification variables.
     */
    private function use(QueryBuilder $builder, KeysetColumn $column): string
    {
        $dql = $this->expression($builder, $column);

        return $column->sort !== null || $dql === null ? $this->expressions[$column->column]->dqlFor($this->uses++) : $dql;
    }

    private function path(string $column): string
    {
        if (!self::isPath($column)) {
            throw new \LogicException(\sprintf('"%s" is not a valid Doctrine field path.', $column));
        }

        $alias = $this->aliasOfColumn[$column] ?? $this->rootAlias;
        if (self::isAssociationId($this->metadataFor($column), $column)) {
            return DoctrineIdentifiers::path($this->metadataFor($column), $alias);
        }

        return $alias . '.' . $column;
    }

    /**
     * Whether `$column` is the single id field of `$metadata` and an association, so the
     * keyset reads it through `IDENTITY()`.
     *
     * @param ClassMetadata<object> $metadata
     */
    private static function isAssociationId(ClassMetadata $metadata, string $column): bool
    {
        return !$metadata->isIdentifierComposite
            && $metadata->hasAssociation($column)
            && $metadata->getSingleIdentifierFieldName() === $column;
    }

    /**
     * The metadata whose field types bind `$column`'s boundary values: the routed
     * alias's entity metadata for a non-root (pivot) column, the root entity's
     * otherwise.
     *
     * @return ClassMetadata<object>
     */
    private function metadataFor(string $column): ClassMetadata
    {
        $alias = $this->aliasOfColumn[$column] ?? null;

        return $alias !== null ? ($this->metadataOfAlias[$alias] ?? $this->metadata) : $this->metadata;
    }
}
