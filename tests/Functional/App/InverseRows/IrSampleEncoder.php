<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\Field\IdEncoderInterface;

/**
 * Writes a code backwards.
 */
final class IrSampleEncoder implements IdEncoderInterface
{
    public function encode(mixed $storageKey): string
    {
        return \is_scalar($storageKey) ? \strrev((string) $storageKey) : '';
    }

    public function decode(string $wireId): string
    {
        return \strrev($wireId);
    }
}
