<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\AbstractMtmKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\MtmInMemoryTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\MtmTargetResource;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A queried relation's closure only ever pages by offset, so a cursor paginator, its own or
 * the server's fallback, fails `cache:warmup` with the message the Laravel adapter reports.
 */
final class QueriedPaginatorWarmUpTest extends KernelTestCase
{
    public const string REFUSAL = 'MorphToMany relation "options" declares queriedBy() and is paged by a cursor paginator, but its closure only ever receives an offset window. Give the relation an offset paginator with paginate(), such as PagePaginator or OffsetPaginator.';

    private mixed $errorHandler = null;

    private mixed $exceptionHandler = null;

    protected static function getKernelClass(): string
    {
        return MtmInMemoryTestKernel::class;
    }

    protected function setUp(): void
    {
        $this->errorHandler = \set_error_handler(null);
        \restore_error_handler();
        $this->exceptionHandler = \set_exception_handler(null);
        \restore_exception_handler();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        static::ensureKernelShutdown();
        AbstractMtmKernel::$paging = 'offset';
        MtmTargetResource::$cursor = false;
        $this->restoreHandlers();
    }

    #[Test]
    public function theServersCursorPaginatorFailsWarmUp(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(self::REFUSAL);

        $this->boot('cursor-default');
    }

    #[Test]
    public function itsOwnCursorPaginatorFailsWarmUp(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(self::REFUSAL);

        $this->boot('cursor-own');
    }

    #[Test]
    public function anOffsetPaginatorBootsClean(): void
    {
        $this->boot('offset');

        self::assertNotNull(static::$kernel);
    }

    private function boot(string $paging): void
    {
        static::ensureKernelShutdown();
        AbstractMtmKernel::$paging = $paging;
        $kernel = new MtmInMemoryTestKernel('test', false);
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
