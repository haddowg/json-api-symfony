<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrDoctrineKernel;

final class DoctrineInverseLinkRowsVariantsTest extends InverseLinkRowsVariantsTest
{
    use SeedsInverseRows;

    protected static function getKernelClass(): string
    {
        return IrDoctrineKernel::class;
    }
}
