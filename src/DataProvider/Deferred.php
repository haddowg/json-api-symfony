<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

/**
 * The result of a read a {@see DefersBatchesInterface} provider queued and hasn't run yet.
 *
 * @template T
 */
final class Deferred
{
    private bool $settled = false;

    private mixed $value = null;

    public function __construct(private readonly DefersBatchesInterface $provider) {}

    /**
     * @param T $value
     */
    public function resolve(mixed $value): void
    {
        $this->value = $value;
        $this->settled = true;
    }

    public function isSettled(): bool
    {
        return $this->settled;
    }

    public function provider(): DefersBatchesInterface
    {
        return $this->provider;
    }

    /**
     * The read's value. In a step of an include level it waits until the batcher settles
     * the level; anywhere else it settles the provider at once.
     *
     * @return T
     *
     * @throws \LogicException when the provider settles without resolving it
     */
    public function wait(): mixed
    {
        if (!$this->settled && IncludeLevelRun::isStep(\Fiber::getCurrent())) {
            \Fiber::suspend($this);
        }
        if (!$this->settled) {
            $this->provider->settleDeferred();
        }
        if (!$this->settled) {
            throw new \LogicException(\sprintf('%s::settleDeferred() left a deferred read unresolved.', $this->provider::class));
        }

        /** @var T */
        return $this->value;
    }
}
