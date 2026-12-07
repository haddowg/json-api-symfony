<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * An owner served by another Symfony kernel in the same process, for core's
 * {@see \haddowg\JsonApi\Remote\InProcessTransport}: each read is handled by that kernel
 * as a main request, through its routing, firewall and listeners, with no network.
 *
 * The kernel must be its own instance, never the one handling the current request: the
 * bundle's request lifecycle keeps per-request state in shared services, so a read
 * nested inside the same kernel would overwrite the caller's. A kernel already handling
 * a request is refused.
 */
final class HttpKernelRequestHandler implements RequestHandlerInterface
{
    private ?HttpKernelInterface $resolved = null;

    /**
     * @param HttpKernelInterface|\Closure(): HttpKernelInterface $kernel   the owner's kernel, or a closure building it on first use
     * @param string                                              $basePath the path the owner's routes are mounted under, prefixed to each read
     */
    public function __construct(
        private readonly HttpKernelInterface|\Closure $kernel,
        private readonly HttpMessageFactoryInterface $responses,
        private readonly string $basePath = '',
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $kernel = $this->kernel();
        if ($kernel instanceof KernelInterface && self::isHandling($kernel)) {
            throw new \LogicException('The owner\'s kernel is already handling a request. Serve an in-process owner from a kernel instance of its own.');
        }

        $uri = $request->getUri();
        $path = \rtrim($this->basePath, '/') . $uri->getPath();
        $query = $uri->getQuery();

        $server = [];
        foreach ($request->getHeaders() as $name => $values) {
            $server['HTTP_' . \strtoupper(\str_replace('-', '_', (string) $name))] = \implode(', ', $values);
        }

        $symfonyRequest = Request::create($query === '' ? $path : $path . '?' . $query, $request->getMethod(), [], [], [], $server);
        $response = $kernel->handle($symfonyRequest);
        if ($kernel instanceof TerminableInterface) {
            $kernel->terminate($symfonyRequest, $response);
        }

        return $this->responses->createResponse($response);
    }

    private function kernel(): HttpKernelInterface
    {
        if ($this->resolved === null) {
            $kernel = $this->kernel;
            $this->resolved = $kernel instanceof \Closure ? $kernel() : $kernel;
        }

        return $this->resolved;
    }

    private static function isHandling(KernelInterface $kernel): bool
    {
        try {
            $container = $kernel->getContainer();
        } catch (\LogicException) {
            return false;
        }

        $requests = $container->has('request_stack') ? $container->get('request_stack') : null;

        return $requests instanceof \Symfony\Component\HttpFoundation\RequestStack && $requests->getCurrentRequest() !== null;
    }
}
