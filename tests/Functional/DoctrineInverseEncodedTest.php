<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded\IeCatalog;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded\IeDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Test;

final class DoctrineInverseEncodedTest extends InverseEncodedConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return IeDoctrineKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = $this->entityManager();
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        foreach (IeCatalog::graph() as $objects) {
            foreach ($objects as $object) {
                $entityManager->persist($object);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function onlyATypeWithAnEncoderReadsTheEncodedIdsFirst(): void
    {
        self::assertCount(1, $this->rowReads('tunes?filter[mixed]=1'));
        self::assertCount(1, $this->rowReads('tunes?filter[unmixed]=1'));

        // One read of the encoded ids, then the page and its total.
        self::assertCount(3, $this->rowReads('clips?filter[mixtapeName]=Dawn'));
        // Two inverses in a row read theirs once each.
        self::assertCount(4, $this->rowReads('clips?filter[shelfName]=Open'));
        self::assertCount(3, $this->rowReads('reels?filter[shelfName]=Open'));
    }

    #[Test]
    public function theReadOfTheEncodedIdsLeavesOutTheKeysAndTheRowsOfOtherOwners(): void
    {
        [$read, $page] = $this->rowReads('clips?filter[mixtapeName]=Dawn');

        $held = $this->entityManager()->getConnection()->fetchFirstColumn($read, ['clip', 'cut', 0, 'Dawn']);
        \sort($held);
        self::assertSame(['', '7-seven', '888888', 'clip-', 'clip-2', 'clip-999999', 'garbage'], $held);

        // The page binds the two ids that decode, one naming no clip, and none of the keys.
        self::assertStringNotContainsString('CASE', $page);
        self::assertStringContainsString('OR i0_.id IN (?, ?)', $page);
    }

    #[Test]
    public function withNoEncodedIdsOnlyTheExistenceTestRemains(): void
    {
        $this->entityManager()->getConnection()->executeStatement("DELETE FROM ie_mixtape_item WHERE itemId LIKE 'clip-%'");

        self::assertStringNotContainsString(' OR ', $this->rowReads('clips?filter[mixed]=1')[1]);
        self::assertStringNotContainsString(' OR ', $this->rowReads('clips?filter[unmixed]=1')[1]);
        self::assertSame(['clip-1', 'clip-3'], $this->page('clips?filter[mixed]=1')[0]);
    }

    /**
     * The statements reading link rows that `$path` runs.
     *
     * @return list<string>
     */
    private function rowReads(string $path): array
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $this->entityManager()->clear();
        $logger->reset();
        $this->page($path);

        return \array_values(\array_filter($logger->statements(), static fn(string $sql): bool => \preg_match('/ie_(mixtape|shelf)_item/', $sql) === 1));
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
