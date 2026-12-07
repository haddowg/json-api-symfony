<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Tests\Support;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The test environment's stand-in for the favorites' owner: it passes every read on,
 * until a test takes the owner down, when it answers `503`.
 */
final class SwitchableOwner implements RequestHandlerInterface
{
    public bool $down = false;

    public function __construct(private readonly RequestHandlerInterface $owner) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->down ? new Response(503) : $this->owner->handle($request);
    }
}
