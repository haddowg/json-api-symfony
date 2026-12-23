<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrDoctrineKernel;

/**
 * {@see InverseLinkRowsServersTest} over Doctrine, where the types with no resource stay in
 * memory: a member no entity maps, and owners Doctrine doesn't serve.
 */
final class DoctrineInverseLinkRowsServersTest extends InverseLinkRowsServersTest
{
    use SeedsInverseRows;

    protected static function getKernelClass(): string
    {
        return IrDoctrineKernel::class;
    }
}
