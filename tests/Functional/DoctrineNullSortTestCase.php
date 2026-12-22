<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\NullSort\NsFixtures;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see NullSortConformanceTestCase} on Doctrine, adding the pivot pages the in-memory
 * provider doesn't sort.
 */
abstract class DoctrineNullSortTestCase extends NullSortConformanceTestCase
{
    #[Test]
    public function aPivotRelatedEndpointPutsNullLast(): void
    {
        self::assertSame(['s3', 's1', 's2'], $this->ids('/ns-charts/c1/entries?sort=position'));
        self::assertSame(['s2', 's1', 's3'], $this->ids('/ns-charts/c1/entries?sort=-position'));
    }

    #[Test]
    public function aPivotPagePutsNullLast(): void
    {
        foreach (['position' => [['s3', 's1', 's2'], ['s6', 's5']], '-position' => [['s2', 's1', 's3'], ['s5', 's6']]] as $sort => [$c1, $c2]) {
            $charts = $this->linkageByParent('/ns-charts?include=entries&relatedQuery[entries][sort]=' . $sort, 'entries');
            self::assertSame(['c1' => $c1, 'c2' => $c2], $charts, $sort);
        }
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $graph = NsFixtures::graph();
        foreach ([...$graph['charts'], ...$graph['songs'], ...$graph['entries']] as $row) {
            $entityManager->persist($row);
        }
        $entityManager->flush();
        $entityManager->clear();
    }
}
