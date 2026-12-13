<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\DataPersister\BeforeCommitValidation;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcFactory;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcInMemoryTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcScenario;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Contracts\Service\ResetInterface;

/**
 * {@see BeforeCommitValidationConformanceTestCase} on the in-memory persisters, whose
 * transaction is a snapshot of both stores taken through one coordinator.
 */
final class InMemoryBeforeCommitValidationTest extends BeforeCommitValidationConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return BcInMemoryTestKernel::class;
    }

    protected function afterBoot(): void
    {
        BcFactory::reset();
        BcScenario::reset();
    }

    #[Test]
    public function aWorkerResetForgetsAWriteLeftOpen(): void
    {
        $collector = static::getContainer()->get(BeforeCommitValidation::class);
        self::assertInstanceOf(BeforeCommitValidation::class, $collector);
        // A write that never closed its scope, in a worker.
        $collector->open();

        $resetter = static::getContainer()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();

        // The next write checks before it commits again.
        self::assertSame(422, $this->handle('/bcEntries/1', 'PATCH', $this->entry(id: '1', kind: 'side'))->getStatusCode());
        self::assertSame(['alpha'], BcScenario::$checked);
    }
}
