<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Holds an instant as its Unix time, in a type no date type is a parent of.
 */
final class CyMomentType extends Type
{
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getIntegerTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        return match (true) {
            $value === null => null,
            $value instanceof \DateTimeInterface => $value->getTimestamp(),
            default => throw new \InvalidArgumentException('Not a value of cy_moment.'),
        };
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if (!\is_numeric($value)) {
            throw new \InvalidArgumentException('Not a value of cy_moment.');
        }

        return new \DateTimeImmutable('@' . (int) $value);
    }

    public function getName(): string
    {
        return 'cy_moment';
    }
}
