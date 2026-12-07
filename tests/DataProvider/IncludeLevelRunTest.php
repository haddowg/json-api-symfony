<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider;

use haddowg\JsonApiBundle\DataProvider\Deferred;
use haddowg\JsonApiBundle\DataProvider\DefersBatchesInterface;
use haddowg\JsonApiBundle\DataProvider\IncludeLevelRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IncludeLevelRun::class)]
#[CoversClass(Deferred::class)]
final class IncludeLevelRunTest extends TestCase
{
    #[Test]
    public function waitingStepsSettleTogetherAndFinishInTheOrderTheyStarted(): void
    {
        $crm = new UppercasingProvider();
        $billing = new UppercasingProvider();
        /** @var IncludeLevelRun<string> $run */
        $run = new IncludeLevelRun();

        $ran = [];
        $run->start(static fn(): array => [$crm->read('a')], true);
        $run->start(static function () use (&$ran): array {
            $ran[] = 'local';

            return ['local'];
        }, false);
        self::assertSame(['local'], $ran, 'a step that cannot wait runs at once');
        $run->start(static fn(): array => [$billing->read('b'), $crm->read('c')], true);
        $run->start(static fn(): array => ['d'], true);
        self::assertSame([], $crm->settled, 'nothing is read until the level settles');

        self::assertSame(['A', 'local', 'B', 'C', 'd'], $run->settle(), 'every step\'s result, in the order the steps started');
        self::assertSame([['a'], ['c']], $crm->settled, 'the first round settles every waiting read; a later read waits for the next');
        self::assertSame([['b']], $billing->settled);
    }

    #[Test]
    public function aReadOutsideAStepSettlesAtOnce(): void
    {
        $provider = new UppercasingProvider();

        self::assertSame('X', $provider->read('x'));
        self::assertSame([['x']], $provider->settled);
    }

    #[Test]
    public function aStepSuspendedBySomethingElseIsRefused(): void
    {
        /** @var IncludeLevelRun<string> $run */
        $run = new IncludeLevelRun();

        $this->expectException(\LogicException::class);
        $run->start(static function (): array {
            \Fiber::suspend('elsewhere');

            return [];
        }, true);
    }

    #[Test]
    public function aProviderThatLeavesAReadUnresolvedIsRefused(): void
    {
        $provider = new UppercasingProvider(resolves: false);

        $this->expectException(\LogicException::class);
        $provider->read('x');
    }
}

/**
 * Queues each read and answers it upper-cased when it settles, recording the values each
 * settle answered.
 */
final class UppercasingProvider implements DefersBatchesInterface
{
    /** @var list<list<string>> */
    public array $settled = [];

    /** @var list<array{string, Deferred<string>}> */
    private array $queued = [];

    public function __construct(private readonly bool $resolves = true) {}

    public function read(string $value): string
    {
        /** @var Deferred<string> $deferred */
        $deferred = new Deferred($this);
        $this->queued[] = [$value, $deferred];

        return $deferred->wait();
    }

    public function settleDeferred(): void
    {
        $queued = $this->queued;
        $this->queued = [];
        $this->settled[] = \array_map(static fn(array $entry): string => $entry[0], $queued);
        foreach ($this->resolves ? $queued : [] as [$value, $deferred]) {
            $deferred->resolve(\strtoupper($value));
        }
    }
}
