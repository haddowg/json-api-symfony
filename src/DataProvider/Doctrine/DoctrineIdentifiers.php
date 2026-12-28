<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\GuidType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;

/**
 * Converts and binds single-field entity identifiers through their mapped Doctrine
 * type, so an id that is not a plain int or string works on every read and write
 * path. A Doctrine `uuid` id, for example, is a `Uuid` object in PHP, a 16-byte
 * string in the database on a platform without a native UUID type, and its RFC 4122
 * string on the wire.
 *
 * An id value can arrive in any of those forms: read off an entity, projected by a
 * query, or decoded from the wire. {@see key()} reduces each form to the same string,
 * {@see bind()} and {@see bindList()} bind the database form with the type's binding
 * type, and {@see toPhp()} gives the form an entity holds, which
 * `EntityManager::getReference()` needs.
 *
 * An id that is itself an association, a OneToOne mapped with `#[ORM\Id]`, is the
 * target entity's id: an entity or proxy value reduces to that id, recursively, and
 * converts and binds through the target id's type. DQL addresses such an id as
 * `IDENTITY(alias.field)`, which {@see path()} gives.
 *
 * @internal
 */
final class DoctrineIdentifiers
{
    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    public function platform(): AbstractPlatform
    {
        return $this->entityManager->getConnection()->getDatabasePlatform();
    }

    /**
     * The database form of `$value`, or null when the type cannot convert it.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function toDatabase(ClassMetadata $metadata, mixed $value): mixed
    {
        $value = $this->reduce($metadata, $value);
        if ($value === null) {
            return null;
        }

        $type = $this->type($metadata);
        if ($type === null) {
            return \is_scalar($value) ? $value : null;
        }

        // A strict type converts only its PHP value, so a wire or database form is read back first.
        return self::databaseForm($type, $this->entityManager->getConnection()->getDatabasePlatform(), $value);
    }

    /**
     * Whether a database value of the type `$type` is one the platform can bind: anything,
     * except a `guid` the platform keeps in a native uuid column, such as PostgreSQL, which
     * refuses a value that isn't a UUID with an error rather than finding no row.
     */
    public static function fitsNativeGuid(Type $type, AbstractPlatform $platform, mixed $database): bool
    {
        if (!$type instanceof GuidType || !\is_string($database)) {
            return true;
        }
        if ($platform->getGuidTypeDeclarationSQL([]) === $platform->getStringTypeDeclarationSQL(['fixed' => true, 'length' => 36])) {
            return true;
        }

        return \preg_match('/^\{?[0-9a-f]{8}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{4}-?[0-9a-f]{12}\}?$/i', $database) === 1;
    }

    /**
     * The PHP form of `$value`, as a hydrated entity holds it, or null when the type
     * cannot convert it or the conversion does not round-trip (a non-numeric string
     * against an integer id).
     *
     * @param ClassMetadata<object> $metadata
     */
    public function toPhp(ClassMetadata $metadata, mixed $value): mixed
    {
        $value = $this->reduce($metadata, $value);
        $type = $this->type($metadata);
        if ($type === null) {
            return \is_scalar($value) ? $value : null;
        }

        $database = $this->toDatabase($metadata, $value);
        if ($database === null) {
            return null;
        }

        try {
            $php = $type->convertToPHPValue($database, $this->entityManager->getConnection()->getDatabasePlatform());
        } catch (ConversionException|\InvalidArgumentException|\TypeError|\ValueError) {
            return null;
        }

        return $this->key($metadata, $php) === self::stringOf($database) ? $php : null;
    }

    /**
     * A string that is the same for every form of one id, for keying rows by id.
     * Null when the value is not an id of this type.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function key(ClassMetadata $metadata, mixed $value): ?string
    {
        return self::stringOf($this->toDatabase($metadata, $value));
    }

    /**
     * The wire id of `$value`: the encoder's encoding of its PHP form, or that form
     * as a string when the type has no encoder. A `uuid` id with no encoder is its
     * canonical RFC 4122 string. Null when the value is not an id of this type.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function wireId(ClassMetadata $metadata, mixed $value, ?IdEncoderInterface $encoder): ?string
    {
        if ($value === null) {
            return null;
        }

        $php = $this->toPhp($metadata, $value);
        if ($php === null) {
            return null;
        }

        if ($encoder !== null) {
            return $encoder->encode($php);
        }

        // A uuid-shaped key renders in lower case, as the Id field renders it.
        return \is_scalar($php) || $php instanceof \Stringable ? StoredIdForms::comparable($php instanceof \Stringable ? $php : (string) $php) : null;
    }

    /**
     * The identifier value of a managed `$entity`, or null when it has none or its
     * identifier is composite. An association id gives the target's id.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function valueOf(ClassMetadata $metadata, object $entity): mixed
    {
        if ($metadata->isIdentifierComposite) {
            return null;
        }

        return $this->reduce($metadata, $metadata->getIdentifierValues($entity)[$metadata->getSingleIdentifierFieldName()] ?? null);
    }

    /**
     * The value of `$field` on `$entity`, with an association id reduced to the target's
     * id, as a cursor keyset reads it.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function fieldValue(ClassMetadata $metadata, object $entity, string $field): mixed
    {
        if (!$metadata->isIdentifierComposite && $metadata->hasAssociation($field) && $metadata->getSingleIdentifierFieldName() === $field) {
            return $this->valueOf($metadata, $entity);
        }

        return $metadata->getFieldValue($entity, $field);
    }

    /**
     * The DQL for `$alias`'s single id: `IDENTITY(alias.field)` when the id is an
     * association, since DQL rejects the bare association path in a SELECT, and
     * `alias.field` otherwise. GROUP BY takes the bare path either way.
     *
     * @param ClassMetadata<object> $metadata
     */
    public static function path(ClassMetadata $metadata, string $alias): string
    {
        return self::fieldPath($metadata, $alias, $metadata->getSingleIdentifierFieldName());
    }

    /**
     * The DQL for `$field` of `$alias`: `IDENTITY(alias.field)` when the field is an
     * association, which DQL can't select or compare by its bare path, and `alias.field`
     * otherwise.
     *
     * @param ClassMetadata<object> $metadata
     */
    public static function fieldPath(ClassMetadata $metadata, string $alias, string $field): string
    {
        $path = $alias . '.' . $field;

        return $metadata->hasAssociation($field) ? 'IDENTITY(' . $path . ')' : $path;
    }

    /**
     * Narrows `$builder` to the entities under `$alias` whose ids `$ids` give, each a map
     * of identifier field to value: `IN (…)` over a single id, OR'd tuples over a
     * composite one.
     *
     * @param ClassMetadata<object>      $metadata
     * @param list<array<string, mixed>> $ids
     */
    public function whereIdsAre(QueryBuilder $builder, ClassMetadata $metadata, string $alias, array $ids): void
    {
        if (!$metadata->isIdentifierComposite) {
            $builder->andWhere(self::path($metadata, $alias) . ' IN (:jsonapi_load_ids)');
            $this->bindList($builder, 'jsonapi_load_ids', $metadata, \array_map(static fn(array $id): mixed => \reset($id), $ids));

            return;
        }

        $conditions = [];
        foreach ($ids as $index => $id) {
            $parts = [];
            foreach ($id as $field => $value) {
                $name = \sprintf('jsonapi_load_%d_%s', $index, $field);
                $parts[] = \sprintf('%s = :%s', self::fieldPath($metadata, $alias, $field), $name);
                $type = $this->fieldType($metadata, $field);
                $database = $this->fieldToDatabase($metadata, $field, $value);
                $type === null
                    ? $builder->setParameter($name, $database)
                    : $builder->setParameter($name, $database, $type->getBindingType());
            }
            $conditions[] = '(' . \implode(' AND ', $parts) . ')';
        }
        $builder->andWhere(\implode(' OR ', $conditions));
    }

    /**
     * The DQL that stands for `$alias`'s entity where DQL reads its id, as a COUNT or an
     * entity comparison does: the alias itself, or the id's `IDENTITY()` when the id is
     * an association, which DQL cannot read through the bare alias.
     *
     * @param ClassMetadata<object> $metadata
     */
    public static function entity(ClassMetadata $metadata, string $alias): string
    {
        if ($metadata->isIdentifierComposite || !$metadata->hasAssociation($metadata->getSingleIdentifierFieldName())) {
            return $alias;
        }

        return self::path($metadata, $alias);
    }

    /**
     * The DQL that matches the single-valued association at `$association`
     * (`pivot.track`) to the entity `$alias` names: `pivot.track = alias`, or
     * `IDENTITY(pivot.track) = IDENTITY(alias.field)` when that entity's id is an
     * association, since DQL compares an association only to an alias or a parameter.
     *
     * @param ClassMetadata<object> $metadata the metadata of the entity `$alias` names
     */
    public static function joins(string $association, ClassMetadata $metadata, string $alias): string
    {
        $entity = self::entity($metadata, $alias);

        return $entity === $alias
            ? $association . ' = ' . $alias
            : 'IDENTITY(' . $association . ') = ' . $entity;
    }

    /**
     * The field holding the id of the entity `$metadata` maps, for a type whose id field
     * declares `$column`: that column when the entity maps it, else the entity's single
     * identifier field, which may be an association.
     *
     * @param ClassMetadata<object> $metadata
     */
    public static function idField(ClassMetadata $metadata, string $column): string
    {
        if ($metadata->hasField($column) || $metadata->hasAssociation($column) || $metadata->isIdentifierComposite) {
            return $column;
        }

        return $metadata->getSingleIdentifierFieldName();
    }

    /**
     * The single-valued association on `$metadata` whose one foreign-key column is the
     * column `$field` maps, when `$field` is a field mapped beside it.
     *
     * @param ClassMetadata<object> $metadata
     */
    public static function foreignKeyAssociation(ClassMetadata $metadata, string $field): ?string
    {
        if (!$metadata->hasField($field)) {
            return null;
        }

        $column = $metadata->getColumnName($field);
        foreach ($metadata->getAssociationNames() as $association) {
            if (!$metadata->isSingleValuedAssociation($association) || $metadata->isAssociationInverseSide($association) || !$metadata->isAssociationWithSingleJoinColumn($association)) {
                continue;
            }

            if ($metadata->getSingleAssociationJoinColumnName($association) === $column) {
                return $association;
            }
        }

        return null;
    }

    /**
     * Reduces an entity or proxy held by an association id to the target's own id,
     * through as many association ids as the chain has. The UnitOfWork's copy is read
     * first, so a proxy is never initialised.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function reduce(ClassMetadata $metadata, mixed $value): mixed
    {
        while (\is_object($value) && !$metadata->isIdentifierComposite) {
            $field = $metadata->getSingleIdentifierFieldName();
            if (!$metadata->hasAssociation($field)) {
                break;
            }

            $metadata = $this->entityManager->getClassMetadata($metadata->getAssociationTargetClass($field));
            if ($metadata->isIdentifierComposite) {
                return null;
            }

            $unitOfWork = $this->entityManager->getUnitOfWork();
            $identifier = $unitOfWork->isInIdentityMap($value)
                ? $unitOfWork->getEntityIdentifier($value)
                : $metadata->getIdentifierValues($value);
            $value = $identifier[$metadata->getSingleIdentifierFieldName()] ?? null;
        }

        return $value;
    }

    /**
     * The Doctrine type a value compared with `$field` of `$metadata` converts through:
     * the target's id type for a single-valued association, else the field's own mapped
     * type. Null when the field is neither, or its id is composite.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function fieldType(ClassMetadata $metadata, string $field): ?Type
    {
        if ($metadata->hasAssociation($field)) {
            return $metadata->isSingleValuedAssociation($field)
                ? $this->type($this->entityManager->getClassMetadata($metadata->getAssociationTargetClass($field)))
                : null;
        }

        $type = $metadata->hasField($field) ? $metadata->getTypeOfField($field) : null;

        return $type !== null && Type::hasType($type) ? Type::getType($type) : null;
    }

    /**
     * The database form of a value of `$field`, in whatever form it arrives: the PHP
     * value a hydrated entity holds (a `Uuid`, a custom type's value object), the
     * database form a raw read returns, or a wire string. Null when the type converts it
     * neither way, so it can be no stored value of the field.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function fieldToDatabase(ClassMetadata $metadata, string $field, mixed $value): mixed
    {
        if ($metadata->hasAssociation($field)) {
            return $metadata->isSingleValuedAssociation($field)
                ? $this->toDatabase($this->entityManager->getClassMetadata($metadata->getAssociationTargetClass($field)), $value)
                : null;
        }

        $type = $this->fieldType($metadata, $field);
        if ($type === null) {
            return \is_scalar($value) ? $value : ($value instanceof \Stringable ? (string) $value : null);
        }

        return self::databaseForm($type, $this->entityManager->getConnection()->getDatabasePlatform(), $value);
    }

    /**
     * The PHP form of a value of `$field`, as a hydrated entity holds it, in whatever form
     * the value arrives. Null when the type can't convert it.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function fieldToPhp(ClassMetadata $metadata, string $field, mixed $value): mixed
    {
        $type = $this->fieldType($metadata, $field);
        if ($type === null || $metadata->hasAssociation($field)) {
            return $value;
        }

        $platform = $this->entityManager->getConnection()->getDatabasePlatform();
        $database = self::databaseForm($type, $platform, $value);
        if ($database === null) {
            return null;
        }

        try {
            return $type->convertToPHPValue($database, $platform);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A string that is the same for every form of one value of `$field`, for keying rows
     * by it. Null when the value is not one the field can hold.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function fieldKey(ClassMetadata $metadata, string $field, mixed $value): ?string
    {
        return self::stringOf($this->fieldToDatabase($metadata, $field, $value));
    }

    /**
     * The values to bind for an `IN (...)` against `$field` of `$metadata`, each in its
     * database form, and the array type to bind them with. A value the field's type can't
     * convert is dropped, since it can match no row.
     *
     * @param ClassMetadata<object> $metadata
     * @param iterable<mixed>       $values
     *
     * @return array{list<mixed>, ArrayParameterType|null}
     */
    public function fieldListParameter(ClassMetadata $metadata, string $field, iterable $values): array
    {
        $type = $this->fieldType($metadata, $field);
        $converted = [];
        foreach ($values as $value) {
            $database = $this->fieldToDatabase($metadata, $field, $value);
            if ($database !== null) {
                $converted[] = $database;
            }
        }

        return [$converted, $type === null ? null : self::listType($type)];
    }

    /**
     * `$value` converted to `$type`'s database form on `$platform`, trying it as the PHP
     * value first and as a database value read back otherwise, or null when neither
     * converts or the result is a `guid` the platform can't bind.
     */
    public static function databaseForm(Type $type, AbstractPlatform $platform, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        try {
            $database = $type->convertToDatabaseValue($value, $platform);
        } catch (\Throwable) {
            try {
                $database = $type->convertToDatabaseValue($type->convertToPHPValue($value, $platform), $platform);
            } catch (\Throwable) {
                return null;
            }
        }

        // A type that passes a value object through, as a string column does, stores its string form.
        if ($database instanceof \Stringable) {
            $database = (string) $database;
        }
        if ($database === null || !self::fitsNativeGuid($type, $platform, $database)) {
            return null;
        }

        // An integer column holds no other value, and PostgreSQL refuses one with an error.
        if (($type instanceof IntegerType || $type instanceof SmallIntType || $type instanceof BigIntType) && !\is_int($database) && !(\is_string($database) && \preg_match('/^-?\d+$/', $database) === 1)) {
            return null;
        }

        return $database;
    }

    /**
     * Each of `$keys` once for every case a text column may keep a uuid-like key in
     * ({@see StoredIdForms::forms()}), so a lookup matches either case and an index on the
     * column still serves it, and whether any key has a second case.
     *
     * @param iterable<mixed> $keys
     *
     * @return array{list<mixed>, bool}
     */
    public static function caseForms(iterable $keys): array
    {
        $forms = [];
        $differ = false;
        foreach ($keys as $key) {
            $keyForms = StoredIdForms::forms(null, [$key]);
            $differ = $differ || \count($keyForms) > 1;
            \array_push($forms, ...$keyForms);
        }

        return [$forms, $differ];
    }

    /**
     * Whether a value of `$type` is stored as text, so `LOWER()` reads it: a string type,
     * or a `guid` on a platform with no native uuid column.
     */
    public function storesAsText(?Type $type): bool
    {
        // A guid is a string type, but a native uuid column has no LOWER().
        if ($type instanceof GuidType) {
            $platform = $this->entityManager->getConnection()->getDatabasePlatform();

            return $platform->getGuidTypeDeclarationSQL([]) === $platform->getStringTypeDeclarationSQL(['fixed' => true, 'length' => 36]);
        }

        return $type instanceof StringType || $type instanceof TextType;
    }

    /**
     * Binds one id to `:$name` in its database form, with the type's binding type.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function bind(QueryBuilder $builder, string $name, ClassMetadata $metadata, mixed $value): QueryBuilder
    {
        $type = $this->type($metadata);
        if ($type === null) {
            return $builder->setParameter($name, $value);
        }

        return $builder->setParameter($name, $this->toDatabase($metadata, $value), $type->getBindingType());
    }

    /**
     * Binds a list of ids to `:$name` for an `IN (...)`, each in its database form,
     * with the array form of the type's binding type. Values the type cannot convert
     * are dropped.
     *
     * @param ClassMetadata<object> $metadata
     * @param iterable<mixed>       $values
     */
    public function bindList(QueryBuilder $builder, string $name, ClassMetadata $metadata, iterable $values): QueryBuilder
    {
        $type = $this->type($metadata);
        if ($type === null) {
            return $builder->setParameter($name, \is_array($values) ? \array_values($values) : \iterator_to_array($values, false));
        }

        $converted = [];
        foreach ($values as $value) {
            $database = $this->toDatabase($metadata, $value);
            if ($database !== null) {
                $converted[] = $database;
            }
        }

        return $builder->setParameter($name, $converted, self::listType($type));
    }

    /**
     * The Doctrine type of the single identifier field, or of the target's id when
     * that field is an association. Null for a composite id.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function type(ClassMetadata $metadata): ?Type
    {
        if ($metadata->isIdentifierComposite) {
            return null;
        }

        $field = $metadata->getSingleIdentifierFieldName();
        if ($metadata->hasAssociation($field)) {
            return $this->type($this->entityManager->getClassMetadata($metadata->getAssociationTargetClass($field)));
        }

        if (!$metadata->hasField($field)) {
            return null;
        }

        $type = $metadata->getTypeOfField($field);

        return $type !== null && Type::hasType($type) ? Type::getType($type) : null;
    }

    /**
     * The array parameter type matching a type's binding type. DBAL 4 has enum cases
     * and DBAL 3 int constants under the same names, so the return is left untyped.
     *
     * @return ArrayParameterType
     */
    public static function listType(Type $type): mixed
    {
        return match ($type->getBindingType()) {
            ParameterType::INTEGER => ArrayParameterType::INTEGER,
            ParameterType::BINARY, ParameterType::LARGE_OBJECT => ArrayParameterType::BINARY,
            ParameterType::ASCII => ArrayParameterType::ASCII,
            default => ArrayParameterType::STRING,
        };
    }

    private static function stringOf(mixed $value): ?string
    {
        return \is_scalar($value) || $value instanceof \Stringable ? (string) $value : null;
    }
}
