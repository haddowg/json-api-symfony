<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Holds a {@see CyGrade} as its level.
 */
final class CyGradeType extends Type
{
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getIntegerTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        return match (true) {
            $value === null => null,
            $value instanceof CyGrade => $value->level(),
            default => throw new \InvalidArgumentException('Not a value of cy_grade.'),
        };
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?CyGrade
    {
        if ($value === null) {
            return null;
        }
        if (!\is_numeric($value)) {
            throw new \InvalidArgumentException('Not a value of cy_grade.');
        }

        return match ((int) $value) {
            1 => CyGrade::Low,
            2 => CyGrade::Mid,
            default => CyGrade::High,
        };
    }

    public function getName(): string
    {
        return 'cy_grade';
    }
}
