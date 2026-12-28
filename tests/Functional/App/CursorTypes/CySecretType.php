<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

/**
 * Scrambles a text under a fresh random key each time, as an encrypting type does, so one text
 * is never stored the same way twice.
 */
final class CySecretType extends StringType
{
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $key = \random_bytes(8);

        return \bin2hex($key) . '.' . \base64_encode($value ^ \str_pad('', \strlen($value), $key));
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }
        [$key, $text] = \is_string($value) && \str_contains($value, '.') ? \explode('.', $value, 2) : throw new \InvalidArgumentException('Not a value of cy_secret.');
        $text = (string) \base64_decode($text, true);

        return $text ^ \str_pad('', \strlen($text), (string) \hex2bin($key));
    }

    public function getName(): string
    {
        return 'cy_secret';
    }
}
