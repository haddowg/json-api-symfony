<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\NamedServer\NamedServerSecurityTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\NamedServer\ResourcesOnServerPass;

/**
 * {@see DoctrineRelatedRowReadGateTest} with its resources on a named server.
 */
final class DoctrineNamedServerRelatedRowReadGateTest extends DoctrineRelatedRowReadGateTest
{
    use RequestsNamedServer;

    protected static function getKernelClass(): string
    {
        return NamedServerSecurityTestKernel::class;
    }

    protected function linkageServer(): string
    {
        return ResourcesOnServerPass::SERVER;
    }
}
