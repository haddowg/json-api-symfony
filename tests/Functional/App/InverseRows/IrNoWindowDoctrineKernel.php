<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

/**
 * {@see IrDoctrineKernel} with window functions off, so a page is read per parent.
 */
final class IrNoWindowDoctrineKernel extends IrDoctrineKernel
{
    protected function name(): string
    {
        return 'inverse-rows-doctrine-no-window';
    }

    protected function windowFunctions(): bool
    {
        return false;
    }
}
