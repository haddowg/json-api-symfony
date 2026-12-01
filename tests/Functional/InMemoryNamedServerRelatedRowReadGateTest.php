<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\NamedServer\NamedServerInMemorySecurityTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\NamedServer\ResourcesOnServerPass;

/**
 * {@see InMemoryRelatedRowReadGateTest} with its resources on a named server.
 */
final class InMemoryNamedServerRelatedRowReadGateTest extends InMemoryRelatedRowReadGateTest
{
    use RequestsNamedServer;

    protected static function getKernelClass(): string
    {
        return NamedServerInMemorySecurityTestKernel::class;
    }

    protected function linkageServer(): string
    {
        return ResourcesOnServerPass::SERVER;
    }
}
