<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

/**
 * Runs the steps of one include level for the {@see RelatedIncludeBatcher}. A step loads
 * one relation and returns what the walk descends into next.
 *
 * A step that may read through a {@see DefersBatchesInterface} provider runs in a fiber, so
 * a {@see Deferred} it waits on pauses it. Every other step runs as a plain call. After each
 * step, every provider a paused step waits on that {@see ProgressesDeferredInterface} moves
 * its reads along. {@see settle()} then settles every provider a paused step waits on, resumes the steps
 * until they finish, and returns every step's result in the order the steps started, so the
 * walk descends into the whole level below at once.
 *
 * @internal
 *
 * @template TNext
 */
final class IncludeLevelRun
{
    /** @var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, true>|null */
    private static ?\WeakMap $steps = null;

    /** @var array<int, array{fiber: \Fiber<mixed, mixed, mixed, mixed>, waitsOn: Deferred<mixed>}> */
    private array $waiting = [];

    /** @var array<int, list<TNext>> */
    private array $finished = [];

    private int $started = 0;

    /**
     * Whether `$fiber` runs a step of an include level.
     *
     * @param \Fiber<mixed, mixed, mixed, mixed>|null $fiber
     */
    public static function isStep(?\Fiber $fiber): bool
    {
        return $fiber !== null && self::$steps !== null && isset(self::$steps[$fiber]);
    }

    /**
     * Runs `$step` until it finishes or waits on a deferred read. Only a step that `$defers`
     * can wait. {@see settle()} returns its result.
     *
     * @param \Closure(): list<TNext> $step
     */
    public function start(\Closure $step, bool $defers): void
    {
        $order = $this->started++;
        if (!$defers) {
            $this->finished[$order] = $step();
            $this->progress();

            return;
        }

        /** @var \Fiber<mixed, mixed, mixed, mixed> $fiber */
        $fiber = new \Fiber($step);
        self::$steps ??= new \WeakMap();
        self::$steps[$fiber] = true;

        $suspended = $fiber->start();
        if ($fiber->isTerminated()) {
            $this->finished[$order] = self::result($fiber);
        } else {
            $this->waiting[$order] = ['fiber' => $fiber, 'waitsOn' => self::deferred($suspended)];
        }
        $this->progress();
    }

    /**
     * Settles the reads the waiting steps wait on, resumes each step until it finishes, and
     * returns every step's result in the order the steps started.
     *
     * @return list<TNext>
     */
    public function settle(): array
    {
        $finished = $this->finished;
        $this->finished = [];
        while ($this->waiting !== []) {
            $providers = [];
            foreach ($this->waiting as $entry) {
                if (!$entry['waitsOn']->isSettled()) {
                    $provider = $entry['waitsOn']->provider();
                    $providers[\spl_object_id($provider)] = $provider;
                }
            }
            foreach ($providers as $provider) {
                $provider->settleDeferred();
            }

            $waiting = $this->waiting;
            $this->waiting = [];
            foreach ($waiting as $order => $entry) {
                $suspended = $entry['fiber']->resume();
                if ($entry['fiber']->isTerminated()) {
                    $finished[$order] = self::result($entry['fiber']);

                    continue;
                }
                $this->waiting[$order] = ['fiber' => $entry['fiber'], 'waitsOn' => self::deferred($suspended)];
            }
        }

        \ksort($finished);
        $next = [];
        foreach ($finished as $result) {
            foreach ($result as $item) {
                $next[] = $item;
            }
        }

        return $next;
    }

    /**
     * Moves along the reads the paused steps wait on, for each provider that can do so
     * without waiting, so they progress while the next step runs.
     */
    private function progress(): void
    {
        $providers = [];
        foreach ($this->waiting as $entry) {
            $provider = $entry['waitsOn']->provider();
            if ($provider instanceof ProgressesDeferredInterface && !$entry['waitsOn']->isSettled()) {
                $providers[\spl_object_id($provider)] = $provider;
            }
        }
        foreach ($providers as $provider) {
            $provider->progressDeferred();
        }
    }

    /**
     * @param \Fiber<mixed, mixed, mixed, mixed> $fiber
     *
     * @return list<TNext>
     */
    private static function result(\Fiber $fiber): array
    {
        /** @var list<TNext> */
        return $fiber->getReturn();
    }

    /**
     * @return Deferred<mixed>
     */
    private static function deferred(mixed $suspended): Deferred
    {
        if (!$suspended instanceof Deferred) {
            throw new \LogicException('An include step was suspended by something other than a deferred read. A data provider read may wait only on a Deferred.');
        }

        return $suspended;
    }
}
