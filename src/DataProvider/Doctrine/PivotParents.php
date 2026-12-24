<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;

/**
 * The parents a pivot query reads for, as its rows hold them: which rows are theirs, and
 * which parent a row names. Every pivot read scopes, groups, partitions and picks its one
 * row per member through it, so a query is written once for both shapes of the parent side.
 *
 * A row either points at its parent through a `ManyToOne`, or, on an inverse relation
 * ({@see PivotAssociation::$inverse}), holds the parent's stored type and its key. A key
 * there may be stored in any of {@see InverseLinkRows::keyForms()}, so one parent's rows can
 * hold several values. {@see discriminator()} reads each as the same parent: the column
 * itself when every parent has one form, the lower-cased column when the forms differ only
 * in case, and otherwise the parent's position, through a `CASE` over its forms. The column
 * is compared as it is in a `WHERE`, so an index on it serves the query.
 *
 * @internal
 */
final readonly class PivotParents
{
    /**
     * @param string                       $property the row's association to the parent, or its key field
     * @param list<mixed>                  $keys     every form of every parent's key
     * @param ArrayParameterType|int|null  $listType the array type to bind an inverse relation's keys with
     * @param bool                         $lowers   whether the discriminator lower-cases the column
     * @param array<int, list<mixed>>      $cases    each parent's key forms, when the discriminator is its position
     * @param array<array-key, int>        $positions each parent's position, by the key its rows' discriminator reads as
     * @param list<object>                 $parents
     * @param bool                         $single   whether one parent is read alone, so its rows need no telling apart
     * @param ClassMetadata<object>        $rows     the association entity
     * @param ClassMetadata<object>|null   $metadata the parent entity, `null` for a parent no entity maps
     */
    private function __construct(
        private DoctrineIdentifiers $ids,
        private DoctrineAlternateKeys $alternateKeys,
        private IdEncoderResolver $idEncoders,
        private ClassMetadata $rows,
        private ?ClassMetadata $metadata,
        private string $property,
        private ?InverseLinkRows $inverse,
        private array $keys,
        private mixed $listType,
        private bool $lowers,
        private array $cases,
        private array $positions,
        private array $parents,
        private bool $single,
    ) {}

    /**
     * @param list<object> $parents
     */
    public static function of(
        EntityManagerInterface $entityManager,
        DoctrineIdentifiers $ids,
        DoctrineAlternateKeys $alternateKeys,
        IdEncoderResolver $idEncoders,
        PivotAssociation $association,
        array $parents,
        bool $single = false,
    ): self {
        $rows = $entityManager->getClassMetadata($association->entityClass);
        if ($association->inverse !== null) {
            $metadata = $entityManager->getMetadataFactory()->isTransient($parents[0]::class) ? null : $entityManager->getClassMetadata($parents[0]::class);

            return self::ofKeys($entityManager, $ids, $alternateKeys, $idEncoders, $rows, $metadata, $association->inverse, $parents, $single);
        }

        $metadata = $entityManager->getClassMetadata($parents[0]::class);
        $values = \array_map(static fn(object $parent): mixed => $ids->valueOf($metadata, $parent), $parents);
        [$keys, $differ] = DoctrineIdentifiers::caseForms($values);
        $positions = [];
        foreach ($values as $position => $value) {
            $key = $ids->key($metadata, $value);
            if ($key !== null) {
                $positions[StoredIdForms::comparable($key)] = $position;
            }
        }

        return new self($ids, $alternateKeys, $idEncoders, $rows, $metadata, $association->parentProperty, null, $keys, null, $differ && $ids->storesAsText($ids->type($metadata)), [], $positions, $parents, $single);
    }

    /**
     * @param ClassMetadata<object>      $rows
     * @param ClassMetadata<object>|null $metadata
     * @param list<object>     $parents
     */
    private static function ofKeys(
        EntityManagerInterface $entityManager,
        DoctrineIdentifiers $ids,
        DoctrineAlternateKeys $alternateKeys,
        IdEncoderResolver $idEncoders,
        ClassMetadata $rows,
        ?ClassMetadata $metadata,
        InverseLinkRows $inverse,
        array $parents,
        bool $single,
    ): self {
        $field = $inverse->idField();
        $type = $ids->fieldType($rows, $field);
        $postgres = $entityManager->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform;

        $cases = [];
        $folded = [];
        $exact = [];
        $manyForms = false;
        $caseOnly = $ids->storesAsText($type);
        foreach ($parents as $position => $parent) {
            $cases[$position] = [];
            $key = self::key($ids, $alternateKeys, $idEncoders, $metadata, $inverse, $parent);
            foreach ($key === null ? [] : $inverse->keyForms($key) as $form) {
                $database = $ids->fieldToDatabase($rows, $field, $form);
                $string = \is_scalar($database) ? (string) $database : null;
                // PostgreSQL refuses a text parameter that isn't UTF-8, which no column there holds.
                if ($string === null || isset($cases[$position][$string]) || ($postgres && \is_string($database) && $caseOnly && !\mb_check_encoding($database, 'UTF-8'))) {
                    continue;
                }
                $cases[$position][$string] = $database;
                $caseOnly = $caseOnly && ($folded[\strtolower($string)] ?? $position) === $position;
                $folded[\strtolower($string)] = $position;
                $exact[$string] = $position;
            }
            $manyForms = $manyForms || \count($cases[$position]) > 1;
            $caseOnly = $caseOnly && \count(\array_unique(\array_map(\strtolower(...), \array_map(\strval(...), \array_keys($cases[$position]))))) <= 1;
        }

        return new self(
            $ids,
            $alternateKeys,
            $idEncoders,
            $rows,
            $metadata,
            $field,
            $inverse,
            \array_merge(...\array_map(\array_values(...), $cases)),
            $type === null ? null : DoctrineIdentifiers::listType($type),
            $manyForms && $caseOnly,
            $manyForms && !$caseOnly ? \array_map(\array_values(...), $cases) : [],
            // A case-insensitive column matches a key held in another case.
            $caseOnly ? $folded : $exact,
            $parents,
            $single,
        );
    }

    /**
     * Narrows `$builder` to the parents' rows of the association entity under `$alias`.
     */
    public function scope(QueryBuilder $builder, string $alias): void
    {
        if ($this->inverse === null) {
            \assert($this->metadata !== null);
            $parameter = $this->single ? 'jsonapi_parent' : 'jsonapi_parents';
            $builder->andWhere(\sprintf('%s.%s IN (:%s)', $alias, $this->property, $parameter));
            $this->ids->bindList($builder, $parameter, $this->metadata, $this->keys);

            return;
        }

        $types = $this->inverse->storedTypes();
        if ($this->keys === [] || $types === []) {
            $builder->andWhere('1 = 0');

            return;
        }

        $builder->andWhere($this->matches($alias));
        $builder->setParameter('jsonapi_inverse_types', $types);
        $this->bind($builder, 'jsonapi_inverse_keys', $this->keys);
        if (!$this->single) {
            foreach ($this->cases as $position => $forms) {
                if ($forms !== []) {
                    $this->bind($builder, 'jsonapi_inverse_key_' . $position, $forms);
                }
            }
        }
    }

    /**
     * The DQL a row under `$alias` names its parent by, the same for every row of one
     * parent. {@see positionOf()} reads it back.
     */
    public function discriminator(string $alias): string
    {
        $column = $this->inverse === null
            ? \sprintf('IDENTITY(%s.%s)', $alias, $this->property)
            : \sprintf('%s.%s', $alias, $this->property);
        if ($this->lowers) {
            return \sprintf('LOWER(%s)', $column);
        }
        if ($this->cases === []) {
            return $column;
        }

        $when = [];
        foreach ($this->cases as $position => $forms) {
            if ($forms !== []) {
                $when[] = \sprintf('WHEN %s IN (:jsonapi_inverse_key_%d) THEN %d', $column, $position, $position);
            }
        }

        return $when === [] ? $column : \sprintf('CASE %s ELSE %d END', \implode(' ', $when), \count($this->cases));
    }

    /**
     * The DQL saying the row under `$other` has the same parent as the scoped row under
     * `$alias`.
     */
    public function sameParent(string $other, string $alias): string
    {
        if ($this->inverse === null) {
            return $this->single
                ? \sprintf('%s.%s IN (:jsonapi_parent)', $other, $this->property)
                : \sprintf('IDENTITY(%1$s.%3$s) = IDENTITY(%2$s.%3$s)', $other, $alias, $this->property);
        }
        if ($this->single) {
            return $this->matches($other);
        }

        return \sprintf('%s.%s IN (:jsonapi_inverse_types) AND %s = %s', $other, $this->inverse->typeField(), $this->discriminator($other), $this->discriminator($alias));
    }

    /**
     * The position among the parents of the one a row's {@see discriminator()} names, or
     * `null` when it names none of them.
     */
    public function positionOf(mixed $value): ?int
    {
        if ($this->inverse === null) {
            \assert($this->metadata !== null);
            $key = $this->ids->key($this->metadata, $value);

            return $key === null ? null : $this->positions[StoredIdForms::comparable($key)] ?? null;
        }
        if ($this->cases !== []) {
            return \is_numeric($value) && isset($this->parents[(int) $value]) ? (int) $value : null;
        }

        $key = $this->ids->fieldKey($this->rows, $this->property, $value);

        return $key === null ? null : $this->positions[$key] ?? $this->positions[\strtolower($key)] ?? null;
    }

    /**
     * Each parent's wire id as `$type`, by its position. A parent with none is left out.
     *
     * @return array<int, string>
     */
    public function wireIds(string $type): array
    {
        $wireIds = [];
        foreach ($this->parents as $position => $parent) {
            $wireId = $this->metadata !== null
                ? $this->alternateKeys->wireIdOf($type, $this->metadata, $parent)
                : self::unmappedWireId($this->idEncoders, $type, $parent);
            if ($wireId !== null) {
                $wireIds[$position] = $wireId;
            }
        }

        return $wireIds;
    }

    private function matches(string $alias): string
    {
        \assert($this->inverse !== null);

        return \sprintf('%1$s.%2$s IN (:jsonapi_inverse_types) AND %1$s.%3$s IN (:jsonapi_inverse_keys)', $alias, $this->inverse->typeField(), $this->property);
    }

    /**
     * @param list<mixed> $values
     */
    private function bind(QueryBuilder $builder, string $name, array $values): void
    {
        $this->listType === null ? $builder->setParameter($name, $values) : $builder->setParameter($name, $values, $this->listType);
    }

    /**
     * The key an inverse relation's rows hold for `$parent`: its alternate key when they
     * store those, else its primary key.
     *
     * @param ClassMetadata<object>|null $metadata
     */
    private static function key(DoctrineIdentifiers $ids, DoctrineAlternateKeys $alternateKeys, IdEncoderResolver $idEncoders, ?ClassMetadata $metadata, InverseLinkRows $inverse, object $parent): string|int|\Stringable|null
    {
        if ($metadata === null) {
            $key = Accessor::get($parent, $idEncoders->idFieldOf($inverse->memberType)?->lookupColumn() ?? 'id');
        } else {
            $alternate = $inverse->storesAlternateKeys() ? $alternateKeys->field($inverse->memberType) : null;
            $key = $alternate !== null ? $metadata->getFieldValue($parent, $alternate) : $ids->valueOf($metadata, $parent);
        }

        return \is_string($key) || \is_int($key) || $key instanceof \Stringable ? $key : null;
    }

    private static function unmappedWireId(IdEncoderResolver $idEncoders, string $type, object $parent): ?string
    {
        $key = Accessor::get($parent, $idEncoders->idFieldOf($type)?->lookupColumn() ?? 'id');
        if (!\is_string($key) && !\is_int($key) && !$key instanceof \Stringable) {
            return null;
        }

        return $idEncoders->encoderFor($type)?->encode($key) ?? StoredIdForms::comparable($key);
    }
}
