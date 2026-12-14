<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedMorph;

final class CmPublisherResource extends CmCompanyResource
{
    public static string $type = 'cm-publishers';

    /**
     * Publishers declare no `peers`, so their empty whitelist never judges it.
     */
    public function getAllowedIncludePaths(): array
    {
        return [];
    }

    public function maxIncludeDepth(): int
    {
        return 1;
    }
}
