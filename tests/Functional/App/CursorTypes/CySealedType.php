<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\BinaryType;

/**
 * Text kept encrypted in a column of raw bytes, under a key that changes on every write.
 */
final class CySealedType extends BinaryType
{
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $key = \random_bytes(8);

        return $key . ($value ^ \str_pad('', \strlen($value), $key));
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        $value = \is_resource($value) ? \stream_get_contents($value) : $value;
        if (!\is_string($value)) {
            return null;
        }
        $text = \substr($value, 8);

        return $text ^ \str_pad('', \strlen($text), \substr($value, 0, 8));
    }

    public function getName(): string
    {
        return 'cy_sealed';
    }
}
