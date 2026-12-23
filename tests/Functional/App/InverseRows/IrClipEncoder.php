<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\Field\IdEncoderInterface;

final class IrClipEncoder implements IdEncoderInterface
{
    public function encode(mixed $storageKey): string
    {
        return 'clip-' . (\is_scalar($storageKey) ? (string) $storageKey : '');
    }

    public function decode(string $wireId): ?int
    {
        return \preg_match('/^clip-(\d+)$/', $wireId, $matches) === 1 ? (int) $matches[1] : null;
    }
}
