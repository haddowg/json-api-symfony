<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\NullSort;

/**
 * {@see NsDoctrineKernel} with window functions off, so includes read per parent.
 */
final class NsPerParentKernel extends NsDoctrineKernel
{
    protected function windowFunctions(): bool
    {
        return false;
    }
}
