<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use haddowg\JsonApiBundle\Tests\Functional\App\Through\Doctrine\ThroughDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\Through\ThroughFixtures;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see WhereMatchesConformanceTestCase} on the Doctrine provider, where `false` is the
 * `CASE` form over the children's captured predicates and a column reached through a path
 * is compared inside the same scoped correlated `EXISTS` a traversal builds.
 */
final class DoctrineWhereMatchesTest extends WhereMatchesConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return ThroughDoctrineTestKernel::class;
    }

    protected static function brokenKernel(): string
    {
        return ThroughDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        foreach (ThroughFixtures::graph() as $entities) {
            foreach ($entities as $entity) {
                $entityManager->persist($entity);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function falseIsTheCaseFormInTheIdsQuery(): void
    {
        $logger = $this->logger();
        $logger->reset();
        self::assertSame(['3', '5', '6'], $this->leadIds('filter[ownerVisible]=false'));

        $ids = $logger->statements()[0] ?? '';
        self::assertMatchesRegularExpression('/CASE WHEN \(?EXISTS \(SELECT/i', $ids);
        self::assertMatchesRegularExpression('/THEN 1 ELSE 0 END = 0/i', $ids);
        // The ids query, then the load: no query per row.
        self::assertSame(2, $logger->queryCount());
    }

    #[Test]
    public function aColumnThroughAPathIsOneCorrelatedExists(): void
    {
        $logger = $this->logger();
        $logger->reset();
        self::assertSame(['1', '2', '4'], $this->leadIds('filter[afterOwner]'));

        $ids = $logger->statements()[0] ?? '';
        self::assertSame(1, \substr_count(\strtoupper($ids), 'EXISTS'), $ids);
        self::assertSame(2, $logger->queryCount());
    }

    private function logger(): QueryCountingLogger
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);

        return $logger;
    }
}
