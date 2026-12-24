<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrInMemoryKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An inverse relation nothing can back, or one that would show what its forward relation
 * withholds, fails the cache warm-up on every provider.
 */
final class InverseLinkRowsWarmUpTest extends TestCase
{
    private mixed $errorHandler = null;

    private mixed $exceptionHandler = null;

    protected function setUp(): void
    {
        $this->errorHandler = \set_error_handler(null);
        \restore_error_handler();
        $this->exceptionHandler = \set_exception_handler(null);
        \restore_exception_handler();
    }

    protected function tearDown(): void
    {
        IrKernel::$variant = 'plain';
        while (($handler = \set_error_handler(static fn(): bool => false)) !== null && $handler !== $this->errorHandler) {
            \restore_error_handler();
            \restore_error_handler();
        }
        \restore_error_handler();
        while (($handler = \set_exception_handler(null)) !== null && $handler !== $this->exceptionHandler) {
            \restore_exception_handler();
            \restore_exception_handler();
        }
        \restore_exception_handler();
    }

    #[Test]
    public function aForwardRelationThatCannotBackItIsRefused(): void
    {
        $refusals = [
            'unregistered-owner' => 'Relation "playlists" on resource type "tracks" is the inverse of "items" on type "playlists", but "playlists" is not registered on this server',
            'unknown-relation' => 'Relation "playlists" on resource type "tracks" is the inverse of "nothing" on type "playlists", but "playlists" declares no relation of that name',
            'not-by-rows' => 'is not a MorphToMany declared with identifiedByRows()',
            'undeclared-member' => 'that relation doesn\'t declare "tracks" as a member type',
        ];
        foreach ($refusals as $variant => $message) {
            $this->assertRefused(IrDoctrineKernel::class, $variant, $message);
            $this->assertRefused(IrInMemoryKernel::class, $variant, $message);
        }
    }

    #[Test]
    public function aRestrictedForwardRelationIsRefusedUntilTheInverseSaysWhoMayReadIt(): void
    {
        foreach ([IrDoctrineKernel::class, IrInMemoryKernel::class] as $kernel) {
            $this->assertRefused($kernel, 'forward-secured', 'Relation "playlists" on resource type "tracks" is the inverse of "items" on type "playlists", which has a read permission the inverse does not inherit');
            $this->assertRefused($kernel, 'forward-hidden', 'which is hidden, so the inverse would show what that relation withholds');
            self::assertNull($this->boot($kernel, 'forward-secured-cleared'));
        }
    }

    #[Test]
    public function aWhereHasMatchingOverItIsRefused(): void
    {
        foreach ([IrDoctrineKernel::class, IrInMemoryKernel::class] as $kernel) {
            $this->assertRefused($kernel, 'matching', 'Filter "matching" is a WhereHasMatching over "playlists", the inverse of the relation "items", which it can\'t cross.');
        }
    }

    #[Test]
    public function rowsDoctrineCanNotQueryAreRefused(): void
    {
        $this->assertRefused(IrDoctrineKernel::class, 'unmapped-rows', 'which it names with through(), is not a Doctrine entity');
        $this->assertRefused(IrDoctrineKernel::class, 'owner-field', 'the owner field "note" is not a ManyToOne of');
        $this->assertRefused(IrDoctrineKernel::class, 'incomparable-key', 'has a type SQL can\'t compare with the key of');
    }

    #[Test]
    public function anOrderByAPivotFieldNeedsAProviderThatQueriesTheRows(): void
    {
        $this->assertRefused(IrInMemoryKernel::class, 'pivot-order', 'Relation "orderedPlaylists" on resource type "tracks" is ordered by the pivot field "position"');
        self::assertNull($this->boot(IrDoctrineKernel::class, 'pivot-order'));
    }

    /**
     * @param class-string<IrKernel> $kernel
     */
    private function assertRefused(string $kernel, string $variant, string $message): void
    {
        $refusal = $this->boot($kernel, $variant);
        self::assertNotNull($refusal, $kernel . ' booted ' . $variant);
        self::assertStringContainsString($message, $refusal, $variant);
    }

    /**
     * The message the kernel's warm-up refuses `$variant` with, or `null` when it boots.
     *
     * @param class-string<IrKernel> $kernel
     */
    private function boot(string $kernel, string $variant): ?string
    {
        IrKernel::$variant = $variant;
        $booted = new $kernel('test', false);
        (new \Symfony\Component\Filesystem\Filesystem())->remove($booted->getCacheDir());
        try {
            $booted->boot();

            return null;
        } catch (\LogicException $e) {
            return $e->getMessage();
        } finally {
            $booted->shutdown();
        }
    }
}
