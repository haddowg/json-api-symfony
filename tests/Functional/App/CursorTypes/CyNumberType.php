<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Holds a {@see CyNumber} as its number.
 */
final class CyNumberType extends Type
{
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getIntegerTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        return match (true) {
            $value === null => null,
            $value instanceof CyNumber => $value->value,
            default => throw new \InvalidArgumentException('Not a value of cy_number.'),
        };
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?CyNumber
    {
        if ($value === null) {
            return null;
        }
        if (!\is_numeric($value)) {
            throw new \InvalidArgumentException('Not a value of cy_number.');
        }

        return new CyNumber((int) $value);
    }

    public function getName(): string
    {
        return 'cy_number';
    }
}
