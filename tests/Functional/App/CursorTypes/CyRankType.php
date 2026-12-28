<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Holds a {@see CyRank} as its number.
 */
final class CyRankType extends Type
{
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getIntegerTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        return match (true) {
            $value === null => null,
            $value instanceof CyRank => $value->value,
            default => throw new \InvalidArgumentException('Not a value of cy_rank.'),
        };
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?CyRank
    {
        if ($value === null) {
            return null;
        }
        if (!\is_numeric($value)) {
            throw new \InvalidArgumentException('Not a value of cy_rank.');
        }

        return new CyRank((int) $value);
    }

    public function getName(): string
    {
        return 'cy_rank';
    }
}
