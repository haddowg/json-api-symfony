<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\GuidType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\InverseLinkRows;

/**
 * Joins an inverse relation's link rows to the member a filter tests, a row SQL reaches
 * rather than one PHP holds the key of ({@see PivotParents} scopes those). The row's id
 * field is compared with the member's key column as {@see InverseLinkRows::keyForms()} lists
 * the forms: the key, and a uuid-like one in either case.
 *
 * SQL can't encode an id, so for a member type with an id encoder the stored ids that equal
 * no member's key are read first and decoded, and the ones that are wire ids are matched to
 * the key each decodes to. Rows normally hold keys, so that read normally returns nothing.
 *
 * The id field is always compared as it is, so an index on it serves the join.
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
     * The condition joining the rows under `$rowAlias` to the member under `$memberAlias`,
     * its parameters bound on `$bindOn` under names starting with `$stem`.
     *
     * @param ClassMetadata<object>   $member       the member entity
     * @param string|null             $alternateKey the field holding the member's key when the rows store alternate keys, `null` for the primary key
     * @param IdEncoderInterface|null $encoder      the member type's id encoder
     *
     * @throws \LogicException when SQL can't compare the two columns
     */
    public function condition(QueryBuilder $bindOn, PivotAssociation $association, string $rowAlias, ClassMetadata $member, string $memberAlias, ?string $alternateKey, ?IdEncoderInterface $encoder, string $stem): string
    {
        $inverse = $association->inverse;
        \assert($inverse !== null);
        $rows = $this->entityManager->getClassMetadata($association->entityClass);
        $matches = $this->comparison($rows, $inverse->idField(), $rowAlias, $member, $memberAlias, $alternateKey)
            ?? throw new \LogicException(\sprintf('SQL can\'t compare the id field "%s" of %s with the key of %s.', $inverse->idField(), $rows->getName(), $member->getName()));

        $alternatives = [$matches];
        foreach ($encoder === null ? [] : $this->storedWireIds($inverse, $rows, $member, $alternateKey, $encoder) as $index => [$stored, $key]) {
            $alternatives[] = \sprintf('%s.%s = :%s_wire_%d AND %s = :%s_key_%d', $rowAlias, $inverse->idField(), $stem, $index, self::keyPath($member, $memberAlias, $alternateKey), $stem, $index);
            $this->bind($bindOn, \sprintf('%s_wire_%d', $stem, $index), $this->ids->fieldType($rows, $inverse->idField()), $stored);
            $this->bind($bindOn, \sprintf('%s_key_%d', $stem, $index), $this->keyType($member, $alternateKey), $key);
        }

        $bindOn->setParameter($stem . '_types', $inverse->storedTypes());

        return \sprintf(
            '%s.%s IN (:%s_types) AND ((%s))',
            $rowAlias,
            $inverse->typeField(),
            $stem,
            \implode(') OR (', $alternatives),
        );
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
     * The stored ids of the member type that are wire ids, each with the key it decodes to.
     *
     * @param ClassMetadata<object> $rows
     * @param ClassMetadata<object> $member
     *
     * @return list<array{mixed, mixed}>
     */
    private function storedWireIds(InverseLinkRows $inverse, ClassMetadata $rows, ClassMetadata $member, ?string $alternateKey, IdEncoderInterface $encoder): array
    {
        $comparison = $this->comparison($rows, $inverse->idField(), 'jsonapi_inverse_row', $member, 'jsonapi_inverse_member', $alternateKey);
        $held = $this->entityManager->createQueryBuilder()
            ->select('1')
            ->from($member->getName(), 'jsonapi_inverse_member')
            ->where((string) $comparison);
        $found = $this->entityManager->createQueryBuilder()
            ->select(\sprintf('DISTINCT jsonapi_inverse_row.%s AS id', $inverse->idField()))
            ->from($rows->getName(), 'jsonapi_inverse_row')
            ->where(\sprintf('jsonapi_inverse_row.%s IN (:jsonapi_inverse_types)', $inverse->typeField()))
            ->andWhere(\sprintf('NOT EXISTS (%s)', $held->getDQL()))
            ->setParameter('jsonapi_inverse_types', $inverse->storedTypes())
            ->getQuery()
            ->getScalarResult();

        $pairs = [];
        foreach ($found as $row) {
            $stored = \is_array($row) ? $row['id'] ?? null : null;
            $wireId = \is_scalar($stored) || $stored instanceof \Stringable ? (string) $stored : '';
            $key = $wireId === '' ? null : $encoder->decode($wireId);
            if ($key === null || \strcasecmp($encoder->encode($key), $wireId) !== 0) {
                continue;
            }
            $database = $alternateKey !== null ? $this->ids->fieldToDatabase($member, $alternateKey, $key) : $this->ids->toDatabase($member, $key);
            if ($database !== null) {
                $pairs[] = [$this->ids->fieldToDatabase($rows, $inverse->idField(), $stored), $database];
            }
        }

        return $pairs;
    }

    private function bind(QueryBuilder $builder, string $name, ?Type $type, mixed $database): void
    {
        $type === null ? $builder->setParameter($name, $database) : $builder->setParameter($name, $database, $type->getBindingType());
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
