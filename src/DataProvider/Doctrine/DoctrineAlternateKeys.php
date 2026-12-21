<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;

/**
 * Translates between the wire ids of a type whose `Id` reads an alternate key and the
 * primary keys its rows keep inside storage.
 *
 * A type has an alternate key when its `Id` reads a mapped field other than the entity's
 * identifier: `Id::make('identifier')` or `Id::make()->storedAs('identifier')`. A wire id
 * of such a type is decoded through its encoder and compared with that field wherever it
 * enters, and a row's wire id is read from it wherever it leaves. Foreign keys, joins and
 * paging keep the primary key. A computed id, or one rendered by `serializeUsing()`, reads
 * no column, so it maps back to the primary key as before.
 *
 * @internal
 */
final class DoctrineAlternateKeys
{
    /**
     * @var array<string, string|null> `server\0type => field`
     */
    private array $fields = [];

    /**
     * @param array<string, class-string> $entityClassByType
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly IdEncoderResolver $idEncoders,
        private readonly DoctrineIdentifiers $ids,
        private readonly array $entityClassByType,
    ) {}

    /**
     * The field holding `$type`'s alternate key, or `null` when its `Id` reads the primary
     * key, or reads no column.
     */
    public function field(string $type): ?string
    {
        $key = $this->idEncoders->boundServer() . "\0" . $type;
        if (!\array_key_exists($key, $this->fields)) {
            $class = $this->entityClassByType[$type] ?? null;
            $this->fields[$key] = $class === null ? null : self::alternateField($this->entityManager->getClassMetadata($class), $this->idEncoders->idFieldOf($type));
        }

        return $this->fields[$key];
    }

    /**
     * The field `$id` reads on the entity `$metadata` maps when it is an alternate key: a
     * mapped field that isn't the identifier. `null` for an `Id` reading the identifier, a
     * field the entity doesn't map, a computed id or one rendered by `serializeUsing()`.
     *
     * @param ClassMetadata<object> $metadata
     */
    public static function alternateField(ClassMetadata $metadata, ?Id $id): ?string
    {
        if ($id === null || $metadata->isIdentifierComposite) {
            return null;
        }

        $column = $id->lookupColumn();

        if (!$metadata->hasField($column) || \in_array($column, $metadata->getIdentifierFieldNames(), true)) {
            return null;
        }

        return $column;
    }

    /**
     * Narrows `$builder` to the rows of `$type` under `$alias` whose alternate key `$field`
     * is one of `$wireIds`, each decoded through the type's encoder and matched in either
     * case when it is uuid-shaped. False when no wire id can be a value of the field, so
     * no row can match.
     *
     * @param ClassMetadata<object> $metadata
     * @param iterable<string>      $wireIds
     */
    public function whereWireIdsAre(QueryBuilder $builder, string $type, ClassMetadata $metadata, string $field, string $alias, iterable $wireIds, string $parameter): bool
    {
        [$values, $listType] = $this->ids->fieldListParameter($metadata, $field, $this->storedForms($type, $wireIds));
        if ($values === []) {
            return false;
        }

        $builder->andWhere(\sprintf('%s.%s IN (:%s)', $alias, $field, $parameter));
        $listType === null ? $builder->setParameter($parameter, $values) : $builder->setParameter($parameter, $values, $listType);

        return true;
    }

    /**
     * The values `$wireIds` may be stored as in the alternate key: each decoded through
     * the type's encoder, in lower and upper case when uuid-shaped.
     *
     * @param iterable<string> $wireIds
     *
     * @return list<mixed>
     */
    public function storedForms(string $type, iterable $wireIds): array
    {
        $encoder = $this->idEncoders->encoderFor($type);
        $forms = [];
        foreach ($wireIds as $wireId) {
            $value = $encoder !== null ? $encoder->decode($wireId) : $wireId;
            if ($value !== null) {
                \array_push($forms, ...StoredIdForms::forms(null, [$value]));
            }
        }

        return $forms;
    }

    /**
     * A string that is the same for every form of one wire id of `$type`, decoded and in
     * any case, for matching wire ids with alternate-key values read back from storage.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function matchKey(string $type, ClassMetadata $metadata, string $field, string $wireId): ?string
    {
        $encoder = $this->idEncoders->encoderFor($type);
        $value = $encoder !== null ? $encoder->decode($wireId) : $wireId;

        return $value === null ? null : $this->keyOfValue($metadata, $field, $value);
    }

    /**
     * {@see matchKey()} for a value of the alternate key as storage or an entity holds it.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function keyOfValue(ClassMetadata $metadata, string $field, mixed $value): ?string
    {
        $key = $this->ids->fieldKey($metadata, $field, $value);

        return $key === null ? null : StoredIdForms::comparable($key);
    }

    /**
     * The wire id of a value of `$type`'s alternate key `$field`: encoded when the type has
     * an encoder, else its string, in lower case when uuid-shaped, as the `Id` renders it.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function wireIdOfValue(string $type, ClassMetadata $metadata, string $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $php = $this->ids->fieldToPhp($metadata, $field, $value);
        if ($php === null) {
            return null;
        }

        $encoder = $this->idEncoders->encoderFor($type);
        if ($encoder !== null) {
            return $encoder->encode($php);
        }

        return \is_scalar($php) || $php instanceof \Stringable ? StoredIdForms::comparable(\is_scalar($php) ? (string) $php : $php) : null;
    }

    /**
     * The wire id of `$entity`, a row of `$type`: read from its alternate key, or from its
     * primary key when it has none.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function wireIdOf(string $type, ClassMetadata $metadata, object $entity): ?string
    {
        $field = $this->field($type);
        if ($field === null) {
            return $this->ids->wireId($metadata, $this->ids->valueOf($metadata, $entity), $this->idEncoders->encoderFor($type));
        }

        return $this->wireIdOfValue($type, $metadata, $field, $metadata->getFieldValue($entity, $field));
    }

    /**
     * A reader of the wire ids of the `$type` rows whose primary keys are among `$keys`,
     * in any form a key arrives in, read for all of them at once: off the rows the entity
     * manager holds, and the rest in one unscoped projection. A key outside `$keys`, or
     * one no row holds, reads as `null`. A type with no alternate key encodes each key
     * with no query.
     *
     * @param ClassMetadata<object> $metadata
     * @param iterable<mixed>       $keys
     *
     * @return \Closure(mixed): ?string
     */
    public function reader(string $type, ClassMetadata $metadata, iterable $keys): \Closure
    {
        if ($this->field($type) === null) {
            $encoder = $this->idEncoders->encoderFor($type);

            return fn(mixed $key): ?string => $this->ids->wireId($metadata, $key, $encoder);
        }

        $wireIds = $this->wireIdsOfKeys($type, $metadata, $keys);

        return function (mixed $key) use ($metadata, $wireIds): ?string {
            $mapKey = $key === null ? null : $this->ids->key($metadata, $key);

            return $mapKey === null ? null : $wireIds[$mapKey] ?? null;
        };
    }

    /**
     * The wire ids of the `$type` rows whose primary keys are `$keys`, keyed by
     * {@see DoctrineIdentifiers::key()}: the rows the entity manager holds are read, and
     * the rest projected in one query. `$extend` applies the type's scope to that query,
     * so a hidden row is left out of the map, and with it every row it would read past
     * the identity map, which then counts as unread.
     *
     * @param ClassMetadata<object>                      $metadata
     * @param iterable<mixed>                            $keys
     * @param (\Closure(QueryBuilder): QueryBuilder)|null $extend
     *
     * @return array<string, string>
     */
    public function wireIdsOfKeys(string $type, ClassMetadata $metadata, iterable $keys, ?\Closure $extend = null): array
    {
        $field = $this->field($type);
        $wireIds = [];
        $pending = [];
        foreach ($keys as $key) {
            $mapKey = $this->ids->key($metadata, $key);
            if ($mapKey === null || isset($wireIds[$mapKey])) {
                continue;
            }

            if ($field === null) {
                $wireId = $extend === null ? $this->ids->wireId($metadata, $key, $this->idEncoders->encoderFor($type)) : null;
                if ($wireId !== null) {
                    $wireIds[$mapKey] = $wireId;

                    continue;
                }
            } elseif ($extend === null && ($managed = $this->managed($metadata, $key)) !== null) {
                $wireId = $this->wireIdOf($type, $metadata, $managed);
                if ($wireId !== null) {
                    $wireIds[$mapKey] = $wireId;
                }

                continue;
            }

            $pending[$mapKey] = $key;
        }

        return $pending === [] ? $wireIds : $wireIds + $this->project($type, $metadata, $field, \array_values($pending), $extend);
    }

    /**
     * The primary keys of the `$type` rows whose wire ids are `$wireIds`, keyed by each
     * wire id as sent, in the form the entity holds them. `$extend` scopes the query. A
     * type with no alternate key decodes each wire id to its primary key with no query.
     *
     * @param ClassMetadata<object>                      $metadata
     * @param iterable<string>                           $wireIds
     * @param (\Closure(QueryBuilder): QueryBuilder)|null $extend
     *
     * @return array<string, mixed>
     */
    public function keysOfWireIds(string $type, ClassMetadata $metadata, iterable $wireIds, ?\Closure $extend = null): array
    {
        $field = $this->field($type);
        $wireIds = \is_array($wireIds) ? \array_values($wireIds) : \iterator_to_array($wireIds, false);
        if ($field === null) {
            $encoder = $this->idEncoders->encoderFor($type);
            $keys = [];
            foreach ($wireIds as $wireId) {
                $value = $encoder !== null ? $encoder->decode($wireId) : $wireId;
                $php = $value === null ? null : $this->ids->toPhp($metadata, $value);
                if ($php !== null) {
                    $keys[$wireId] = $php;
                }
            }

            return $keys;
        }

        if ($wireIds === []) {
            return [];
        }

        $builder = $this->entityManager->createQueryBuilder()
            ->select(\sprintf('%s AS jsonapi_key, jsonapi_row.%s AS jsonapi_alternate', DoctrineIdentifiers::path($metadata, 'jsonapi_row'), $field))
            ->from($metadata->getName(), 'jsonapi_row');
        if (!$this->whereWireIdsAre($builder, $type, $metadata, $field, 'jsonapi_row', $wireIds, 'jsonapi_wire_ids')) {
            return [];
        }
        if ($extend !== null) {
            $builder = $extend($builder);
        }

        $byValue = [];
        foreach ($builder->getQuery()->getScalarResult() as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $valueKey = $this->keyOfValue($metadata, $field, $row['jsonapi_alternate'] ?? null);
            if ($valueKey !== null) {
                $byValue[$valueKey] = $this->ids->toPhp($metadata, $row['jsonapi_key'] ?? null);
            }
        }

        $keys = [];
        foreach ($wireIds as $wireId) {
            $valueKey = $this->matchKey($type, $metadata, $field, $wireId);
            $key = $valueKey === null ? null : $byValue[$valueKey] ?? null;
            if ($key !== null) {
                $keys[$wireId] = $key;
            }
        }

        return $keys;
    }

    /**
     * The values among `$stored`, alternate keys a relation stores for `$type`, whose rows
     * `$extend` admits. A stored value is the column's value, which the type's encoder
     * decodes a wire id to, or the wire id itself, so both readings are tried.
     *
     * @param ClassMetadata<object>                $metadata
     * @param list<mixed>                          $stored
     * @param \Closure(QueryBuilder): QueryBuilder $extend
     *
     * @return list<mixed>
     */
    public function admittedAlternateValues(string $type, ClassMetadata $metadata, string $field, array $stored, \Closure $extend): array
    {
        $encoder = $this->idEncoders->encoderFor($type);
        $readings = [];
        $forms = [];
        foreach ($stored as $index => $value) {
            $candidates = [$value];
            if ($encoder !== null && \is_string($value) && ($decoded = $encoder->decode($value)) !== null) {
                $candidates[] = $decoded;
            }
            foreach ($candidates as $candidate) {
                $key = $this->keyOfValue($metadata, $field, $candidate);
                if ($key !== null) {
                    $readings[$index][] = $key;
                    \array_push($forms, ...StoredIdForms::forms(null, [$candidate]));
                }
            }
        }

        [$values, $listType] = $this->ids->fieldListParameter($metadata, $field, $forms);
        if ($values === []) {
            return [];
        }

        $builder = $this->entityManager->createQueryBuilder()
            ->select(\sprintf('jsonapi_row.%s AS jsonapi_alternate', $field))
            ->from($metadata->getName(), 'jsonapi_row')
            ->where(\sprintf('jsonapi_row.%s IN (:jsonapi_stored_values)', $field));
        $listType === null ? $builder->setParameter('jsonapi_stored_values', $values) : $builder->setParameter('jsonapi_stored_values', $values, $listType);
        $builder = $extend($builder);

        $found = [];
        foreach ($builder->getQuery()->getScalarResult() as $row) {
            $key = \is_array($row) ? $this->keyOfValue($metadata, $field, $row['jsonapi_alternate'] ?? null) : null;
            if ($key !== null) {
                $found[$key] = true;
            }
        }

        $admitted = [];
        foreach ($stored as $index => $value) {
            foreach ($readings[$index] ?? [] as $key) {
                if (isset($found[$key])) {
                    $admitted[] = $value;

                    break;
                }
            }
        }

        return $admitted;
    }

    /**
     * The primary key of the `$type` row whose wire id is `$wireId`, in the form the entity
     * holds it: read off a row the entity manager holds, such as one a linkage check
     * loaded, or else found in one unscoped query. `null` when no row has it.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function keyOfWireId(string $type, ClassMetadata $metadata, string $wireId): mixed
    {
        $field = $this->field($type);
        if ($field === null) {
            return $this->keysOfWireIds($type, $metadata, [$wireId])[$wireId] ?? null;
        }

        $wanted = $this->matchKey($type, $metadata, $field, $wireId);
        if ($wanted === null) {
            return null;
        }

        $unitOfWork = $this->entityManager->getUnitOfWork();
        foreach ($unitOfWork->getIdentityMap()[$metadata->rootEntityName] ?? [] as $entity) {
            if (\is_object($entity) && !$unitOfWork->isUninitializedObject($entity) && $entity instanceof $metadata->name
                && $this->keyOfValue($metadata, $field, $metadata->getFieldValue($entity, $field)) === $wanted) {
                return $this->ids->valueOf($metadata, $entity);
            }
        }

        return $this->keysOfWireIds($type, $metadata, [$wireId])[$wireId] ?? null;
    }

    /**
     * Whether a row of the entity `$metadata` maps already holds `$value`, as the entity
     * holds it, in its alternate key `$field`, in either case when it is uuid-shaped.
     *
     * @param ClassMetadata<object> $metadata
     */
    public function holds(ClassMetadata $metadata, string $field, mixed $value): bool
    {
        [$values, $listType] = $this->ids->fieldListParameter($metadata, $field, StoredIdForms::forms(null, [$value]));
        if ($values === []) {
            return false;
        }

        $builder = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from($metadata->getName(), 'jsonapi_row')
            ->where(\sprintf('jsonapi_row.%s IN (:jsonapi_taken)', $field))
            ->setMaxResults(1);
        $listType === null ? $builder->setParameter('jsonapi_taken', $values) : $builder->setParameter('jsonapi_taken', $values, $listType);

        return $builder->getQuery()->getScalarResult() !== [];
    }

    /**
     * One `SELECT pk, alternate key` over `$keys`, scoped by `$extend`, keyed by
     * {@see DoctrineIdentifiers::key()}. A type with no alternate key reads only the
     * scoped primary keys.
     *
     * @param ClassMetadata<object>                      $metadata
     * @param list<mixed>                                $keys
     * @param (\Closure(QueryBuilder): QueryBuilder)|null $extend
     *
     * @return array<string, string>
     */
    private function project(string $type, ClassMetadata $metadata, ?string $field, array $keys, ?\Closure $extend = null): array
    {
        if ($keys === [] || $metadata->isIdentifierComposite) {
            return [];
        }

        $path = DoctrineIdentifiers::path($metadata, 'jsonapi_row');
        $builder = $this->entityManager->createQueryBuilder()
            ->select($path . ' AS jsonapi_key' . ($field !== null ? ', jsonapi_row.' . $field . ' AS jsonapi_alternate' : ''))
            ->from($metadata->getName(), 'jsonapi_row')
            ->where($path . ' IN (:jsonapi_projected_keys)');
        $this->ids->bindList($builder, 'jsonapi_projected_keys', $metadata, $keys);
        if ($extend !== null) {
            $builder = $extend($builder);
        }

        $encoder = $this->idEncoders->encoderFor($type);
        $wireIds = [];
        foreach ($builder->getQuery()->getScalarResult() as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $key = $this->ids->key($metadata, $row['jsonapi_key'] ?? null);
            $wireId = $field !== null
                ? $this->wireIdOfValue($type, $metadata, $field, $row['jsonapi_alternate'] ?? null)
                : $this->ids->wireId($metadata, $row['jsonapi_key'] ?? null, $encoder);
            if ($key !== null && $wireId !== null) {
                $wireIds[$key] = $wireId;
            }
        }

        return $wireIds;
    }

    /**
     * The initialised row the entity manager holds for primary key `$key`, if any.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function managed(ClassMetadata $metadata, mixed $key): ?object
    {
        $php = $this->ids->toPhp($metadata, $key);
        if ($php === null) {
            return null;
        }

        $entity = $this->entityManager->getUnitOfWork()->tryGetById($php, $metadata->rootEntityName);
        if (!\is_object($entity) || $this->entityManager->getUnitOfWork()->isUninitializedObject($entity)) {
            return null;
        }

        return $entity;
    }
}
