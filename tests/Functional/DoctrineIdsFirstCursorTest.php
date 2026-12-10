<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use haddowg\JsonApiBundle\Tests\Functional\App\Through\Doctrine\ThroughDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\Through\ThroughFixtures;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A cursor page sorted through a relation reads the sort's value from the query. The ids
 * query selects that value beside the id, and the cursor mints from it, so the walk is
 * the same as the in-memory witness's while no lead column but the id is selected to sort.
 */
final class DoctrineIdsFirstCursorTest extends JsonApiFunctionalTestCase
{
    use IdsFirstStatements;

    protected static function getKernelClass(): string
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
    #[Group('spec:fetching-pagination')]
    public function aCursorOverASelectedSortValueMintsFromTheIdsQuery(): void
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);

        $ids = [];
        $next = '/thrLeads?sort=-advertiserName,name&page[kind]=cursor&page[size]=2';
        $pages = 0;
        while ($next !== null) {
            self::assertLessThan(5, ++$pages, 'the walk ends');
            $logger->reset();
            $response = $this->handle($next);
            self::assertSame(200, $response->getStatusCode(), $next . ': ' . $response->getContent());

            $leads = $this->selectsFrom($logger->statements(), 'thr_lead');
            self::assertCount(2, $leads, \implode("\n", $logger->statements()));
            self::assertSame(['id'], $this->selectedColumns($leads[0], 'thr_lead'), $leads[0]);
            // Beside the id it selects the advertiser's name the cursor mints from.
            $select = \substr($leads[0], 0, (int) \stripos($leads[0], ' FROM '));
            self::assertGreaterThan(1, \substr_count($select, ' AS '), $leads[0]);

            $document = $this->decode($response);
            $data = $document['data'] ?? null;
            self::assertIsArray($data);
            foreach ($data as $resource) {
                self::assertIsArray($resource);
                self::assertIsString($resource['id'] ?? null);
                $ids[] = $resource['id'];
            }
            $links = $document['links'] ?? [];
            $link = \is_array($links) ? ($links['next'] ?? null) : null;
            $href = \is_array($link) ? ($link['href'] ?? null) : $link;
            $next = \is_string($href) ? (string) \preg_replace('#^https?://[^/]+#', '', $href) : null;
        }

        // The same walk the in-memory witness gives, null as the largest value.
        self::assertSame(['3', '5', '6', '2', '1', '4'], $ids);
    }
}
