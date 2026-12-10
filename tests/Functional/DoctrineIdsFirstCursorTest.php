<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use haddowg\JsonApiBundle\Tests\Functional\App\Through\Doctrine\GoneOnLoadThrLeadExtension;
use haddowg\JsonApiBundle\Tests\Functional\App\Through\Doctrine\ThroughDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\Through\ThroughFixtures;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A cursor page mints from its ids query's rows: the query selects every keyset value
 * beside the id, a sort reaching through a relation included, and the cursors read them
 * there rather than off the loaded rows. So the walk is the in-memory witness's, and a
 * page whose rows are all gone before their load still mints its next cursor.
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
            // Of the lead it selects only its keyset columns, the id and the name.
            self::assertSame(['id', 'name'], $this->selectedColumns($leads[0], 'thr_lead'), $leads[0]);
            // Beside them it selects the advertiser's name, the cursor's leading value.
            self::assertMatchesRegularExpression('/^SELECT .*\bt\d+_\.name AS .* FROM thr_lead/', $leads[0]);
            // The keyset already ends on the id, so no tiebreak is appended after it.
            self::assertMatchesRegularExpression('/, t0_\.id ASC LIMIT 3$/', $leads[0]);
            self::assertSame(1, \substr_count($leads[0], 't0_.id ASC'), $leads[0]);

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

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aPageWhoseRowsAreAllGoneBeforeTheirLoadStillMintsItsNextCursor(): void
    {
        $first = $this->page('/thrLeads?sort=-advertiserName,name&page[kind]=cursor&page[size]=2');
        self::assertSame(['3', '5'], $first['ids']);
        self::assertIsString($first['next']);

        // Leads 6 and 2, the second page, are gone by the time it loads its rows.
        GoneOnLoadThrLeadExtension::$gone = [6, 2];
        $second = $this->page($first['next']);
        self::assertSame([], $second['ids']);
        self::assertTrue($second['hasMore'], 'the ids query still found a further row');
        self::assertIsString($second['next'], 'the next cursor mints from the ids query\'s rows');

        GoneOnLoadThrLeadExtension::$gone = [];
        $third = $this->page($second['next']);
        self::assertSame(['1', '4'], $third['ids'], 'the next cursor points past the gone page');
    }

    protected function tearDown(): void
    {
        GoneOnLoadThrLeadExtension::$gone = [];

        parent::tearDown();
    }

    /**
     * The ids, the next link and the hasMore meta of the page at `$path`.
     *
     * @return array{ids: list<string>, next: ?string, hasMore: mixed}
     */
    private function page(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
        $document = $this->decode($response);

        $data = $document['data'] ?? null;
        self::assertIsArray($data);
        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertIsString($resource['id'] ?? null);
            $ids[] = $resource['id'];
        }

        $links = $document['links'] ?? [];
        $link = \is_array($links) ? ($links['next'] ?? null) : null;
        $href = \is_array($link) ? ($link['href'] ?? null) : $link;
        $meta = $document['meta'] ?? [];
        $page = \is_array($meta) ? ($meta['page'] ?? []) : [];

        return [
            'ids' => $ids,
            'next' => \is_string($href) ? (string) \preg_replace('#^https?://[^/]+#', '', $href) : null,
            'hasMore' => \is_array($page) ? ($page['hasMore'] ?? null) : null,
        ];
    }
}
