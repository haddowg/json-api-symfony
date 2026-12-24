<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\GuidType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;

/**
 * Joins an inverse relation's link rows to the member a filter tests, a row SQL reaches
 * rather than one PHP holds the key of ({@see PivotParents} scopes those). The row's id
 * field is compared with the member's key column: the key, and a uuid-like one in either
 * case. The id field is always compared as it is, so an index on it serves the join.
 *
 * SQL can't decode an id, so the join finds only rows storing a key. For a member type with
 * an id encoder, {@see rows()} and {@see decodedKeys()} read the ids the matching owners'
 * rows store and decode the ones that are wire ids, and {@see holds()} matches the members
 * whose keys they are, so a filter finds a row storing any of
 * {@see InverseLinkRows::keyForms()}.
 *
 * @internal
 */
final readonly class InverseRowJoin
{
    private DoctrineIdentifiers $ids;

    public function __construct(private EntityManagerInterface $entityManager)
    {
        $this->ids = new DoctrineIdentifiers($entityManager);
    }

    /**
     * The condition joining the rows under `$rowAlias` that store a key to the member under
     * `$memberAlias`, the stored types bound on `$bindOn` as `$parameter`.
     *
     * @param ClassMetadata<object> $member       the member entity
     * @param string|null           $alternateKey the field holding the member's key when the rows store alternate keys, `null` for the primary key
     *
     * @throws \LogicException when SQL can't compare the two columns
     */
    public function condition(QueryBuilder $bindOn, PivotAssociation $association, string $rowAlias, ClassMetadata $member, string $memberAlias, ?string $alternateKey, string $parameter): string
    {
        $inverse = $association->inverse;
        \assert($inverse !== null);
        $rows = $this->entityManager->getClassMetadata($association->entityClass);
        $matches = $this->comparison($rows, $inverse->idField(), $rowAlias, $member, $memberAlias, $alternateKey)
            ?? throw new \LogicException(\sprintf('SQL can\'t compare the id field "%s" of %s with the key of %s.', $inverse->idField(), $rows->getName(), $member->getName()));

        $bindOn->setParameter($parameter, $inverse->storedTypes());

        return \sprintf('%s.%s IN (:%s) AND (%s)', $rowAlias, $inverse->typeField(), $parameter, $matches);
    }

    /**
     * A query for the distinct ids the member type's rows under `$rowAlias` store, each row
     * joined to its owner as `$ownerAlias`, for the caller to narrow by owner. It leaves out
     * an id that is a member's key, whatever scope hides that member, which the join finds.
     *
     * @param ClassMetadata<object> $member
     */
    public function rows(PivotAssociation $association, string $rowAlias, string $ownerAlias, ClassMetadata $member, ?string $alternateKey): QueryBuilder
    {
        $inverse = $association->inverse;
        \assert($inverse !== null);

        $rows = $this->entityManager->createQueryBuilder()
            ->select(\sprintf('DISTINCT %s.%s', $rowAlias, $inverse->idField()))
            ->from($association->entityClass, $rowAlias)
            ->innerJoin(\sprintf('%s.%s', $rowAlias, $association->farProperty), $ownerAlias)
            ->where(\sprintf('%s.%s IN (:jsonapi_inverse_types)', $rowAlias, $inverse->typeField()))
            ->andWhere(\sprintf('%s.%s IS NOT NULL', $rowAlias, $inverse->idField()))
            ->setParameter('jsonapi_inverse_types', $inverse->storedTypes());

        $keyed = $this->keyed($this->entityManager->getClassMetadata($association->entityClass), $inverse->idField(), $rowAlias, $member, $rowAlias . '_key', $alternateKey);

        return $keyed === null ? $rows : $rows->andWhere(\sprintf('NOT EXISTS (SELECT 1 FROM %s %s WHERE %s)', $member->getName(), $rowAlias . '_key', $keyed));
    }

    /**
     * The DQL finding the member whose key the row's id field holds, written so an index on
     * the key serves it, or `null` where none could: a uuid key the column holds as text.
     *
     * @param ClassMetadata<object> $rows
     * @param ClassMetadata<object> $member
     */
    private function keyed(ClassMetadata $rows, string $idField, string $rowAlias, ClassMetadata $member, string $memberAlias, ?string $alternateKey): ?string
    {
        $stored = \sprintf('%s.%s', $rowAlias, $idField);
        $key = self::keyPath($member, $memberAlias, $alternateKey);
        $keyType = $this->keyType($member, $alternateKey);
        if (!$this->ids->storesAsText($this->ids->fieldType($rows, $idField))) {
            return \sprintf('%s = %s', $key, $stored);
        }
        if ($this->ids->storesAsText($keyType)) {
            $case = \sprintf('CASE WHEN LENGTH(%1$s) = 36 THEN %%s(%1$s) ELSE %1$s END', $stored);

            return \sprintf('%1$s = %2$s OR %1$s = %3$s OR %1$s = %4$s', $key, $stored, \sprintf($case, 'LOWER'), \sprintf($case, 'UPPER'));
        }
        if ($keyType === null || !self::isInteger($keyType) || !IntegerTextFunction::supports($this->platform())) {
            return null;
        }

        $configuration = $this->entityManager->getConfiguration();
        if ($configuration->getCustomNumericFunction(IntegerTextFunction::NAME) === null) {
            $configuration->addCustomNumericFunction(IntegerTextFunction::NAME, IntegerTextFunction::class);
        }

        return \sprintf("%1\$s = %3\$s(%2\$s) AND %2\$s = CONCAT(%1\$s, '')", $key, $stored, IntegerTextFunction::NAME);
    }

    /**
     * The keys of the members whose wire ids `$rows` ({@see rows()}) selects, in their
     * database form. An id the encoder doesn't decode, or that isn't what it encodes the
     * decoded key to in any letter case, is no wire id.
     *
     * @param ClassMetadata<object> $member
     *
     * @return list<mixed>
     */
    public function decodedKeys(QueryBuilder $rows, PivotAssociation $association, ClassMetadata $member, ?string $alternateKey, IdEncoderInterface $encoder): array
    {
        $inverse = $association->inverse;
        \assert($inverse !== null);
        $rowMetadata = $this->entityManager->getClassMetadata($association->entityClass);
        $isText = $this->ids->storesAsText($this->ids->fieldType($rowMetadata, $inverse->idField()));

        $found = $rows->getQuery()->getResult(AbstractQuery::HYDRATE_SCALAR_COLUMN);
        $keys = [];
        foreach (\is_array($found) ? $found : [] as $stored) {
            // The column's own form, which only text shares with PHP.
            $stored = $isText ? $stored : $this->ids->fieldToPhp($rowMetadata, $inverse->idField(), $stored);
            $wireId = \is_scalar($stored) || $stored instanceof \Stringable ? (string) $stored : '';
            $key = $wireId === '' ? null : $encoder->decode($wireId);
            if ($key === null || \strcasecmp($encoder->encode($key), $wireId) !== 0) {
                continue;
            }
            $database = $alternateKey !== null ? $this->ids->fieldToDatabase($member, $alternateKey, $key) : $this->ids->toDatabase($member, $key);
            if (\is_scalar($database)) {
                $keys[(string) $database] = $database;
            }
        }

        return \array_values($keys);
    }

    /**
     * The condition keeping the member under `$memberAlias` to those whose key is one of
     * `$keys`, a list bound on `$bindOn` as `$parameter`. It is never null, so its negation
     * keeps a member with no alternate key.
     *
     * @param ClassMetadata<object> $member
     * @param non-empty-list<mixed> $keys
     */
    public function holds(QueryBuilder $bindOn, ClassMetadata $member, string $memberAlias, ?string $alternateKey, array $keys, string $parameter): string
    {
        $path = self::keyPath($member, $memberAlias, $alternateKey);
        if ($alternateKey === null) {
            $this->ids->bindList($bindOn, $parameter, $member, $keys);

            return \sprintf('%s IN (:%s)', $path, $parameter);
        }

        $bindOn->setParameter($parameter, ...$this->ids->fieldListParameter($member, $alternateKey, $keys));

        return \sprintf('(%1$s IS NOT NULL AND %1$s IN (:%2$s))', $path, $parameter);
    }

    /**
     * Whether SQL can compare the rows' id field with the member's key, which a filter
     * crossing the relation needs.
     *
     * @param ClassMetadata<object> $member
     */
    public function comparable(PivotAssociation $association, ClassMetadata $member, ?string $alternateKey): bool
    {
        \assert($association->inverse !== null);

        return $this->comparison($this->entityManager->getClassMetadata($association->entityClass), $association->inverse->idField(), 'r', $member, 'm', $alternateKey) !== null;
    }

    /**
     * The DQL comparing the rows' id field with the member's key, or `null` when no
     * comparison means the same on every platform: text against an integer reads the
     * integer as text, and text against a uuid the uuid as its canonical text where
     * {@see UuidText} can write that.
     *
     * @param ClassMetadata<object> $rows
     * @param ClassMetadata<object> $member
     */
    private function comparison(ClassMetadata $rows, string $idField, string $rowAlias, ClassMetadata $member, string $memberAlias, ?string $alternateKey): ?string
    {
        if ($alternateKey === null && $member->isIdentifierComposite) {
            return null;
        }

        $stored = \sprintf('%s.%s', $rowAlias, $idField);
        $key = self::keyPath($member, $memberAlias, $alternateKey);
        $storedType = $this->ids->fieldType($rows, $idField);
        $keyType = $this->keyType($member, $alternateKey);
        if ($storedType === null || $keyType === null) {
            return null;
        }

        if ($this->ids->storesAsText($storedType)) {
            $eitherCase = \sprintf('%1$s = LOWER(%2$s) OR %1$s = UPPER(%2$s)', $stored, $key);

            return match (true) {
                $keyType instanceof GuidType && $this->ids->storesAsText($keyType) => $eitherCase,
                // Only a uuid-like key, 36 characters long, is kept in either case.
                $this->ids->storesAsText($keyType) => \sprintf('%1$s = %2$s OR (LENGTH(%2$s) = 36 AND (%3$s))', $stored, $key, $eitherCase),
                self::isInteger($keyType) => \sprintf("%s = CONCAT(%s, '')", $stored, $key),
                UuidText::supports($this->platform(), Type::getTypeRegistry()->lookupName($keyType)) => $this->uuidText($stored, $key),
                default => null,
            };
        }

        $same = (self::isInteger($storedType) && self::isInteger($keyType))
            || $storedType::class === $keyType::class
            // Both are the platform's uuid column.
            || (UuidText::supports($this->platform(), Type::getTypeRegistry()->lookupName($storedType)) && $storedType instanceof GuidType && UuidText::supports($this->platform(), Type::getTypeRegistry()->lookupName($keyType)));

        return $same ? $stored . ' = ' . $key : null;
    }

    private function uuidText(string $stored, string $key): string
    {
        $configuration = $this->entityManager->getConfiguration();
        if ($configuration->getCustomStringFunction(UuidText::FUNCTION) === null) {
            $configuration->addCustomStringFunction(UuidText::FUNCTION, UuidTextFunction::class);
        }

        return \sprintf('%1$s = %3$s(%2$s) OR %1$s = UPPER(%3$s(%2$s))', $stored, $key, UuidText::FUNCTION);
    }

    /**
     * @param ClassMetadata<object> $member
     */
    private static function keyPath(ClassMetadata $member, string $alias, ?string $alternateKey): string
    {
        return $alternateKey === null ? DoctrineIdentifiers::path($member, $alias) : $alias . '.' . $alternateKey;
    }

    /**
     * @param ClassMetadata<object> $member
     */
    private function keyType(ClassMetadata $member, ?string $alternateKey): ?Type
    {
        return $alternateKey === null ? $this->ids->type($member) : $this->ids->fieldType($member, $alternateKey);
    }

    private static function isInteger(Type $type): bool
    {
        return $type instanceof IntegerType || $type instanceof SmallIntType || $type instanceof BigIntType;
    }

    private function platform(): AbstractPlatform
    {
        return $this->entityManager->getConnection()->getDatabasePlatform();
    }
}
