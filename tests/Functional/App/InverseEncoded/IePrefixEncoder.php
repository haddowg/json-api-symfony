<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use haddowg\JsonApi\Resource\Field\IdEncoderInterface;

final readonly class IePrefixEncoder implements IdEncoderInterface
{
    public function __construct(private string $prefix) {}

    public function encode(mixed $storageKey): string
    {
        return $this->prefix . (\is_scalar($storageKey) ? (string) $storageKey : '');
    }

    public function decode(string $wireId): ?int
    {
        $key = \str_starts_with($wireId, $this->prefix) ? \substr($wireId, \strlen($this->prefix)) : '';

        return \ctype_digit($key) ? (int) $key : null;
    }
}
