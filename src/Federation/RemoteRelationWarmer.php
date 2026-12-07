<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteRelationValidator;
use haddowg\JsonApiBundle\Server\ServerProvider;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * Runs core's {@see RemoteRelationValidator} over every server at cache warm-up, so a
 * writable relation to a remote type, a foreign key its owner can't filter by, or
 * `admitsLinkage()` on a relation to no remote type fails the build rather than a
 * request. Not optional.
 */
final class RemoteRelationWarmer implements CacheWarmerInterface
{
    /**
     * @param list<string> $serverNames
     */
    public function __construct(
        private readonly ServerProvider $servers,
        private readonly array $serverNames,
    ) {}

    public function isOptional(): bool
    {
        return false;
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        foreach ($this->serverNames as $name) {
            RemoteRelationValidator::validateServer($this->servers->get($name));
        }

        return [];
    }
}
