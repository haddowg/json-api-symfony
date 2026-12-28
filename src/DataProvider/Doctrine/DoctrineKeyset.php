<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\AsciiStringType;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\BooleanType;
use Doctrine\DBAL\Types\DateImmutableType;
use Doctrine\DBAL\Types\DateIntervalType;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\DateTimeType;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\DBAL\Types\DateType;
use Doctrine\DBAL\Types\DecimalType;
use Doctrine\DBAL\Types\FloatType;
use Doctrine\DBAL\Types\GuidType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;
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
    /**
     * Starts a cursor value that is what the column holds, which no PHP value's text does.
     */
    private const string HELD = "\u{1}";

    /**
     * Starts a cursor value that is the base64 of the bytes the column holds.
     */
    private const string BYTES = "\u{2}";

    /**
     * Doctrine's types whose PHP value is the scalar the column holds.
     */
    private const array PLAIN = [
        AsciiStringType::class,
        BigIntType::class,
        BooleanType::class,
        DecimalType::class,
        FloatType::class,
        GuidType::class,
        IntegerType::class,
        SmallIntType::class,
        StringType::class,
        TextType::class,
        'Doctrine\\DBAL\\Types\\EnumType',
        'Doctrine\\DBAL\\Types\\SmallFloatType',
    ];

    /**
     * A column to ask a type its SQL declaration for, which a type may need each of these to write.
     */
    private const array COLUMN = ['length' => 255, 'precision' => 10, 'scale' => 0];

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

    /**
     * @var array<string, ParameterType|int> the binding type of each level whose boundary is what its column holds, by column
     */
    private array $bindsAs = [];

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
                $builder->addSelect(\sprintf('%s AS %s', $this->unconverted($builder, $column), $selected));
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
        $type = $this->typeOf($column);
        if ($type !== null && $this->ids !== null && self::converts($type, $this->ids->platform())) {
            return $this->held($type, $value, $this->ids->platform());
        }
        if ($value === null) {
            return null;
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
     * Whether a cursor carries what a column of the DBAL type `$name` holds rather than the PHP
     * value the type gives, since the database orders by the first and the second may be
     * something else: a text of its own, nothing a cursor can hold, or a value the column keeps
     * encrypted. Doctrine's own scalar types give what the column holds. A date and an interval
     * have a form of their own, and a native uuid is carried as its text.
     */
    public static function converts(string $name, AbstractPlatform $platform): bool
    {
        if (!Type::hasType($name) || self::isDate($name) || self::isInterval($name)) {
            return false;
        }

        $type = Type::getType($name);

        return !\in_array($type::class, self::PLAIN, true)
            && \preg_match('/^uuid|uniqueidentifier/i', $type->getSQLDeclaration(self::COLUMN, $platform)) !== 1;
    }

    /**
     * Whether a column of `$type` holds raw bytes, such as a uuid stored as 16.
     */
    private static function isBytes(Type $type, AbstractPlatform $platform): bool
    {
        return \in_array($type->getBindingType(), [ParameterType::BINARY, ParameterType::LARGE_OBJECT], true)
            || \preg_match('/binary|blob|bytea/i', $type->getSQLDeclaration(self::COLUMN, $platform)) === 1;
    }

    /**
     * The DQL selecting the path `$path` as the column holds it, since Doctrine converts only a
     * bare path with its field's type.
     */
    public static function raw(string $path): string
    {
        return \sprintf('(%s)', $path);
    }

    /**
     * The DQL selecting a level's value for a cursor to mint from: what the column holds for a
     * type that {@see converts()}.
     */
    private function unconverted(QueryBuilder $builder, KeysetColumn $column): string
    {
        $dql = $column->sort !== null ? $this->use($builder, $column) : $this->path($column->column);
        $type = $this->typeOf($column->column);

        return $type !== null && $this->ids !== null && self::isPath($dql) && self::converts($type, $this->ids->platform()) ? self::raw($dql) : $dql;
    }

    /**
     * The cursor value of `$value`, what a column of a type that {@see converts()} holds: the
     * PHP value when the two are the same, and otherwise the column's own behind
     * {@see HELD}, which tells it from the PHP value an earlier cursor holds. Raw bytes are
     * carried as the PHP value's text where the type writes that back as the same bytes, as a
     * uuid's does, and otherwise as base64 behind {@see BYTES}, since a cursor is JSON.
     */
    private function held(string $name, mixed $value, AbstractPlatform $platform): string|int|float|bool|null
    {
        $type = Type::getType($name);
        // PostgreSQL's driver gives a bytea column as a stream, read once per cursor of its row.
        if (\is_resource($value)) {
            $value = (string) \stream_get_contents($value, null, 0);
        }
        $bytes = self::isBytes($type, $platform);
        if ($value === null && $bytes) {
            return null;
        }

        try {
            $php = $value === null ? null : $type->convertToPHPValue($value, $platform);
        } catch (\Throwable) {
            $php = null;
        }
        $form = CursorTokenMinter::coerce($php);
        // A type named like a date's that gives one is bound by its name.
        if ($php instanceof \DateTimeInterface && self::namesDate($name)) {
            return $form;
        }
        if ($value !== null && !\is_scalar($value)) {
            return $form;
        }
        if (\is_string($value) && ($bytes || !\mb_check_encoding($value, 'UTF-8'))) {
            $isText = \is_string($form) && \mb_check_encoding($form, 'UTF-8');

            return $isText && self::written($type, $form, $platform) === $value ? $form : self::BYTES . \base64_encode($value);
        }

        return $form !== null && $value !== null && (string) $form === (string) $value ? $form : self::HELD . \json_encode($value, \JSON_THROW_ON_ERROR);
    }

    /**
     * What the column holds for the cursor value `$value` of a type that {@see converts()}. One
     * without {@see HELD} or {@see BYTES} is the PHP value, which the type writes back. An
     * earlier cursor may hold a form the type can't write, or writes differently each time, as
     * an encrypting type does, or null for a value with no form.
     *
     * @throws CursorStale when `$value` marks no place in the column's order
     */
    private function heldFrom(string $name, string|int|float|bool|null $value, AbstractPlatform $platform, string $parameter): string|int|float|bool|null
    {
        if (\is_string($value) && \str_starts_with($value, self::HELD)) {
            $held = \json_decode(\substr($value, \strlen(self::HELD)), true);

            return (\is_scalar($held) || $held === null) && \json_last_error() === \JSON_ERROR_NONE ? $held : throw new CursorStale($parameter);
        }

        if (\is_string($value) && \str_starts_with($value, self::BYTES)) {
            $bytes = \base64_decode(\substr($value, \strlen(self::BYTES)), true);

            return $bytes !== false ? $bytes : throw new CursorStale($parameter);
        }

        $type = Type::getType($name);
        if ($value === null && self::isBytes($type, $platform)) {
            return null;
        }

        return ($value === null ? null : self::written($type, $value, $platform)) ?? throw new CursorStale($parameter);
    }

    /**
     * The column value `$type` writes for the cursor value `$value`, null when it writes none that
     * reads back as `$value`, or a different one each time.
     */
    private static function written(Type $type, string|int|float|bool $value, AbstractPlatform $platform): string|int|float|bool|null
    {
        try {
            $held = $type->convertToDatabaseValue($value, $platform);
            $again = $type->convertToDatabaseValue($value, $platform);
            $php = CursorTokenMinter::coerce($type->convertToPHPValue($held, $platform));
        } catch (\Throwable) {
            return null;
        }

        return $php !== null && \is_scalar($held) && $held === $again && (string) $php === (string) $value ? $held : null;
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
        $builder->addSelect(\sprintf('%s AS %s%s', $this->unconverted($builder, $column), $this->expressions[$column->column]->valueFromQuery ? '' : 'HIDDEN ', $value));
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
        $values = $this->heldBoundary($builder, $boundary, $columns, $parameter);
        $orParts = [];

        foreach ($columns as $level => $column) {
            // Column i is strictly after the boundary on its own (the four cases).
            // Resolve this BEFORE binding the EQ prefix: the asc + null boundary
            // degenerate drops the whole level, and the prefix's bound parameters
            // would otherwise be orphaned (bound but referenced nowhere in the DQL,
            // which Doctrine rejects with "Too many parameters").
            $after = $this->after($builder, $column, $values[$column->column] ?? null);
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
                $andParts[] = $this->equals($builder, $higher, $values[$higher->column] ?? null);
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
     * The boundary's values with each level's of a type that {@see converts()} replaced by what
     * its column holds, which {@see bind()} then binds as it is.
     *
     * @param list<KeysetColumn> $columns
     *
     * @return array<string, scalar|null>
     */
    private function heldBoundary(QueryBuilder $builder, CursorBoundary $boundary, array $columns, string $parameter): array
    {
        $values = $boundary->values;
        if ($this->ids === null) {
            return $values;
        }

        $platform = $this->ids->platform();
        foreach ($columns as $column) {
            if ($column->sort !== null) {
                $this->expression($builder, $column);
            }
            $type = $this->typeOf($column->column);
            $value = $values[$column->column] ?? null;
            if ($type === null || !self::converts($type, $platform) || self::isNamedDate($type, $value)) {
                $this->assertWritable($type, $value, $platform, $parameter);

                continue;
            }
            $values[$column->column] = $this->heldFrom($type, $value, $platform, $parameter);
            $this->bindsAs[$column->column] = Type::getType($type)->getBindingType();
        }

        return $values;
    }

    /**
     * Asserts that the type `$type` takes the cursor value `$value` as {@see bind()} gives it, such
     * as a date where the column holds one.
     *
     * @throws CursorStale
     */
    private function assertWritable(?string $type, string|int|float|bool|null $value, AbstractPlatform $platform, string $parameter): void
    {
        if ($type === null || $value === null || self::isInterval($type)) {
            return;
        }

        try {
            Type::getType($type)->convertToDatabaseValue($this->dates->toStorage($this->toPhpValue($value, $type), $type), $platform);
        } catch (\Throwable) {
            throw new CursorStale($parameter);
        }
    }

    /**
     * Whether the cursor value `$value` is a date, or none, of a type named like a date's, which
     * {@see bind()} reads as one.
     */
    private static function isNamedDate(string $type, mixed $value): bool
    {
        return self::namesDate($type)
            && ($value === null || (\is_string($value) && !\str_starts_with($value, self::HELD) && !\str_starts_with($value, self::BYTES) && DateTimeParser::tryParse($value) !== null));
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
        if (isset($this->bindsAs[$column->column])) {
            $builder->setParameter($placeholder, $value, $this->bindsAs[$column->column]);

            return $placeholder;
        }

        if ($column->sort !== null) {
            $this->expression($builder, $column);
            $type = $this->expressions[$column->column]->type ?? null;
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
        return self::isDate($type) || (!self::isInterval($type) && self::namesDate($type));
    }

    private static function namesDate(string $type): bool
    {
        return \str_contains(\strtolower($type), 'date') || \str_contains(\strtolower($type), 'time');
    }

    private static function isDate(string $type): bool
    {
        $dbalType = Type::hasType($type) ? Type::getType($type) : null;

        return $dbalType instanceof DateType
            || $dbalType instanceof DateImmutableType
            || $dbalType instanceof DateTimeType
            || $dbalType instanceof DateTimeImmutableType
            || $dbalType instanceof DateTimeTzType
            || $dbalType instanceof DateTimeTzImmutableType
            || $dbalType instanceof TimeType
            || $dbalType instanceof TimeImmutableType;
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
        $builder->addSelect(\sprintf('%s AS %s', $this->unconverted($builder, $column), $alias));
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
