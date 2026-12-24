<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

/**
 * Holds a {@see CyNumber} as its number, under a name that reads like a date's.
 */
final class CyCandidateType extends Type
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
            default => throw new \InvalidArgumentException('Not a value of cy_candidate.'),
        };
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?CyNumber
    {
        if ($value === null) {
            return null;
        }
        if (!\is_numeric($value)) {
            throw new \InvalidArgumentException('Not a value of cy_candidate.');
        }

        return new CyNumber((int) $value);
    }

    public function getName(): string
    {
        return 'cy_candidate';
    }
}
