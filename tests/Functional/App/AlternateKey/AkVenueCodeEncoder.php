<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\Field\IdEncoderInterface;

/**
 * Renders a venue's code as `venue-<code>`.
 */
final class AkVenueCodeEncoder implements IdEncoderInterface
{
    public function encode(mixed $storageKey): string
    {
        return 'venue-' . (\is_scalar($storageKey) ? (string) $storageKey : '');
    }

    public function decode(string $wireId): ?string
    {
        return \str_starts_with($wireId, 'venue-') && \strlen($wireId) > 6 ? \substr($wireId, 6) : null;
    }
}
