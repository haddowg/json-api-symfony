<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\Partition\PartitionedArticleResource;
use haddowg\JsonApiBundle\Tests\Functional\App\Partition\PartitionTestKernel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A collection that partitions by a key naming no comma-separated list filter fails
 * `cache:warmup`, where a partitioned request would otherwise answer `400` or worse.
 */
final class PartitionKeyWarmUpTest extends KernelTestCase
{
    private mixed $errorHandler = null;

    private mixed $exceptionHandler = null;

    protected static function getKernelClass(): string
    {
        return PartitionTestKernel::class;
    }

    protected function setUp(): void
    {
        $this->errorHandler = \set_error_handler(null);
        \restore_error_handler();
        $this->exceptionHandler = \set_exception_handler(null);
        \restore_exception_handler();
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aKeyWhoseFilterTakesNoListFailsWarmUp(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/"articles" partitions its pages by "title", but that filter does not take a comma-separated list/');
        $this->boot('title');
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aKeyNamingNoFilterFailsWarmUp(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/"articles" partitions its pages by "author", but declares no filter with that key/');
        $this->boot('author');
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aListFilterKeyBootsClean(): void
    {
        $this->boot('category');
        self::assertNotNull(static::$kernel);
    }

    private function boot(string $key): void
    {
        static::ensureKernelShutdown();
        PartitionedArticleResource::$key = $key;
        $kernel = new PartitionTestKernel('test', false);
        $this->removeDir($kernel->getCacheDir());
        static::bootKernel(['debug' => false]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        static::ensureKernelShutdown();
        PartitionedArticleResource::$key = 'category';
        $this->restoreHandlers();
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
