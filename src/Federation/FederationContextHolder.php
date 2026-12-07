<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\FederationContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The {@see FederationContext} of the request being handled: the inbound headers every
 * read from an owner forwards. The {@see \haddowg\JsonApiBundle\EventListener\FederationContextListener}
 * fills it from each main request, so a read made where no request is passed, such as
 * `fetchOne()`, still carries the caller's credentials.
 */
final class FederationContextHolder implements ResetInterface
{
    private ?FederationContext $context = null;

    public function set(?FederationContext $context): void
    {
        $this->context = $context;
    }

    /**
     * The current request's context, or one that forwards nothing outside a request.
     */
    public function current(): FederationContext
    {
        return $this->context ?? FederationContext::none();
    }

    public function reset(): void
    {
        $this->context = null;
    }
}
