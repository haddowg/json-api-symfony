<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\EventListener;

use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApiBundle\Federation\FederationContextHolder;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Captures the headers a read from a remote type's owner forwards (`Authorization`, the
 * W3C trace context and `Accept-Language`) from each main request, and starts the remote
 * provider's per-request identity map afresh.
 */
final class FederationContextListener
{
    public function __construct(
        private readonly FederationContextHolder $holder,
        private readonly ?ResetInterface $provider = null,
    ) {}

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $headers = [];
        foreach (FederationContext::FORWARDED as $name) {
            $value = $event->getRequest()->headers->get($name);
            if ($value !== null) {
                $headers[$name] = $value;
            }
        }

        $this->holder->set(FederationContext::of($headers));
        $this->provider?->reset();
    }
}
