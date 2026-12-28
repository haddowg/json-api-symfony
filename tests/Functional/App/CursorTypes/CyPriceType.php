<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Holds a price as its cents: a scalar on both sides, but not the same one.
 */
final class CyPriceType extends Type
{
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getIntegerTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        return match (true) {
            $value === null => null,
            \is_float($value) || \is_int($value) => (int) \round($value * 100),
            default => throw new \InvalidArgumentException('Not a value of cy_price.'),
        };
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?float
    {
        if ($value === null) {
            return null;
        }
        if (!\is_numeric($value)) {
            throw new \InvalidArgumentException('Not a value of cy_price.');
        }

        return (int) $value / 100;
    }

    public function getName(): string
    {
        return 'cy_price';
    }
}
