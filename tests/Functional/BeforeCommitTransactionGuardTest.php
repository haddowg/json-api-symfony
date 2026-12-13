<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcFactory;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcInMemoryTestKernel;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A type checked before commit must be written through a persister that can transact, or
 * a failed check would leave the write stored. The servability warmer refuses the
 * configuration when the cache warms, so a cold-cache boot throws.
 */
final class BeforeCommitTransactionGuardTest extends KernelTestCase
{
    private mixed $errorHandler = null;

    private mixed $exceptionHandler = null;

    protected static function getKernelClass(): string
    {
        return BcInMemoryTestKernel::class;
    }

    protected function setUp(): void
    {
        $this->errorHandler = \set_error_handler(null);
        \restore_error_handler();
        $this->exceptionHandler = \set_exception_handler(null);
        \restore_exception_handler();
        BcFactory::reset();
    }

    protected function tearDown(): void
    {
        BcInMemoryTestKernel::$plainParents = false;
        parent::tearDown();
        static::ensureKernelShutdown();
        $this->restoreHandlers();
    }

    #[Test]
    public function aCheckedTypeOnAPersisterThatCannotTransactFailsTheBuild(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/"bcParents" is checked before commit.*BcPlainPersister does not implement .*TransactionalDataPersisterInterface/s');
        $this->boot(plain: true);
    }

    #[Test]
    public function aCheckedTypeOnATransactionalPersisterBoots(): void
    {
        $this->boot(plain: false);
        self::assertNotNull(static::$kernel);
    }

    private function boot(bool $plain): void
    {
        static::ensureKernelShutdown();
        BcInMemoryTestKernel::$plainParents = $plain;
        $kernel = new BcInMemoryTestKernel('test', false);
        $this->removeDir($kernel->getCacheDir());
        static::bootKernel(['debug' => false]);
    }

    private function restoreHandlers(): void
    {
        while (true) {
            $current = \set_error_handler(static fn(): bool => false);
            \restore_error_handler();
            if ($current === $this->errorHandler) {
                break;
            }
            \restore_error_handler();
        }

        while (true) {
            $current = \set_exception_handler(null);
            \restore_exception_handler();
            if ($current === $this->exceptionHandler) {
                break;
            }
            \restore_exception_handler();
        }
    }

    private function removeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            \assert($file instanceof \SplFileInfo);
            if ($file->isDir()) {
                @\rmdir($file->getPathname());
            } else {
                @\unlink($file->getPathname());
            }
        }

        @\rmdir($dir);
    }
}
