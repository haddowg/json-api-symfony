<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkWrappedKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkWrappingArtistProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see AlternateKeyConformanceTestCase} with `ak-artists` served by an application
 * provider wrapping the Doctrine one: its stored pairs translate because Doctrine keeps its
 * rows, whatever provider is registered for it.
 */
final class DoctrineWrappedAlternateKeyTest extends AlternateKeyConformanceTestCase
{
    use SeedsAlternateKeys;

    protected static function getKernelClass(): string
    {
        return AkWrappedKernel::class;
    }

    #[Test]
    public function theArtistsAreServedByTheWrappingProvider(): void
    {
        $registry = static::getContainer()->get(DataProviderRegistry::class);
        self::assertInstanceOf(DataProviderRegistry::class, $registry);
        self::assertInstanceOf(AkWrappingArtistProvider::class, $registry->forType('ak-artists'));
    }

    protected function assertStoredPair(string $table, int $row, string $column, int|string $primaryKey, string $wireId): void
    {
        self::assertEquals((string) $primaryKey, $this->entityManager()->getConnection()->fetchOne(\sprintf('SELECT %s FROM %s WHERE id = ?', $column, $table), [$row]));
    }

    protected function assertStoredEntries(int $playlist, array $entries): void
    {
        $rows = $this->entityManager()->getConnection()->fetchAllNumeric('SELECT entryType, entryId FROM ak_playlist_entry WHERE playlist_id = ? ORDER BY id', [$playlist]);
        self::assertSame(\array_map(static fn(array $entry): array => [$entry[0], $entry[1]], $entries), $rows);
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
