<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\StaticAnalysis;

use haddowg\JsonApiBundle\Federation\HttpKernelRequestHandler;
use haddowg\JsonApiBundle\Federation\RemoteTypeRegistry;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Never executed. The closures an application hands the federation services: the factory
 * an in-process owner's kernel is built by on first use, and the work a warmer runs for one
 * server's remote types. phpstan-hooks.neon analyses it with PHPStan's default settings, as
 * an application would.
 */
final class FederationClosureTypes
{
    public static function owner(HttpMessageFactoryInterface $responses, KernelInterface $kernel): HttpKernelRequestHandler
    {
        return new HttpKernelRequestHandler(static fn(): KernelInterface => $kernel, $responses, '/catalog');
    }

    public static function warm(RemoteTypeRegistry $types): bool
    {
        return $types->on('admin', static fn(): bool => $types->currentServer() === 'admin');
    }
}
