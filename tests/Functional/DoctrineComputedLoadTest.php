<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad\ClCalls;
use haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad\ClDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad\ClFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad\PreloadFolderImportsExtension;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see ComputedLoadConformanceTestCase} against the Doctrine provider, where every
 * closure returns a lazy proxy: the targets a document reads past their id load in one
 * query per class, not one per target, and linkage alone loads none.
 */
final class DoctrineComputedLoadTest extends ComputedLoadConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return ClDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = $this->entityManager();
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        foreach (ClFixtures::graph() as $items) {
            foreach ($items as $item) {
                $entityManager->persist($item);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function identifierMetaOverALazyAssociationLoadsTheTargetsInOneQuery(): void
    {
        $this->assertQueries('/cl-imports?fields[cl-imports]=creator', ['cl_import' => 2, 'cl_user' => 1]);
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function identifierMetaOverReferencesLoadsTheTargetsInOneQuery(): void
    {
        $this->assertQueries('/cl-imports?fields[cl-imports]=author', ['cl_import' => 2, 'cl_user' => 1]);
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aLinkageOnlyRelationLoadsNoTarget(): void
    {
        $this->assertQueries('/cl-imports?fields[cl-imports]=watcher', ['cl_import' => 2]);
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function anIncludedComputedToManyLoadsItsMembersInOneQuery(): void
    {
        $this->assertQueries('/cl-imports?include=reviewers&fields[cl-imports]=reviewers', ['cl_import' => 2, 'cl_user' => 1]);
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aPaginatedComputedToManyLoadsItsMembersInOneQuery(): void
    {
        $this->assertQueries('/cl-imports?include=pagedReviewers&fields[cl-imports]=pagedReviewers', ['cl_import' => 2, 'cl_user' => 1]);
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aNestedComputedRelationLoadsItsTargetsInOneQuery(): void
    {
        $this->assertQueries('/cl-imports?include=folder.owner&fields[cl-imports]=folder&fields[cl-folders]=owner', ['cl_import' => 2, 'cl_folder' => 1, 'cl_user' => 1]);
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aScopedTypeAdmitsThenLoadsOnlyTheAdmittedTargets(): void
    {
        $statements = $this->assertQueries('/cl-imports?fields[cl-imports]=team', ['cl_import' => 2, 'cl_team' => 2]);

        // The admitted ids alone load: the hidden team 2 is never hydrated.
        $teams = \array_values(\array_filter($statements, static fn(string $sql): bool => \str_contains($sql, 'cl_team')));
        self::assertStringContainsString('hidden', $teams[0]);
        self::assertStringNotContainsString('hidden', \explode(' FROM ', $teams[1])[1] ?? '');
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function lazyCollectionsReturnedWholeLoadInOneQueryPerAssociation(): void
    {
        // The folders' ids and rows, then one fetch-joined query fills every folder's imports.
        $this->assertQueries('/cl-folders?include=contents&fields[cl-folders]=contents&fields[cl-imports]=name', ['cl_folder' => 3]);
        $this->assertQueries('/cl-folders?fields[cl-folders]=contents', ['cl_folder' => 3]);
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function compositeKeyReferencesWhoseIdIsComputedLoadInOneQuery(): void
    {
        $statements = $this->assertQueries('/cl-imports?fields[cl-imports]=badge', ['cl_import' => 2, 'cl_badge' => 1]);

        self::assertStringContainsString(' OR ', $statements[2]);
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function theRelatedEndpointLoadsTheMembersInOneQuery(): void
    {
        $this->assertQueries('/cl-imports/3/reviewers', ['cl_import' => 1, 'cl_user' => 1]);
        $this->assertQueries('/cl-imports/3/author', ['cl_import' => 1, 'cl_user' => 1]);
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aRelationshipQueriesWindowLoadsOnlyWhenTheDocumentReadsPastTheId(): void
    {
        // The window's linkage alone loads nothing; a sort reads the names, and so does an
        // include, each loading the members in one query.
        $this->assertQueries('/cl-imports?fields[cl-imports]=pagedReviewers&relatedQuery[pagedReviewers][page][size]=1', ['cl_import' => 2]);
        $this->assertQueries('/cl-imports?fields[cl-imports]=pagedReviewers&relatedQuery[pagedReviewers][sort]=-name', ['cl_import' => 2, 'cl_user' => 1]);
        $this->assertQueries('/cl-imports?include=pagedReviewers&fields[cl-imports]=pagedReviewers&relatedQuery[pagedReviewers][page][size]=1', ['cl_import' => 2, 'cl_user' => 1]);
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aLazyToManyThatRendersLinksOnlyIgnoresItsRelatedQuery(): void
    {
        // Nothing loaded the collections, so the linkage stays links only and loads nothing.
        $statements = $this->assertQueries('/cl-folders?fields[cl-folders]=imports&relatedQuery[imports][sort]=-name', ['cl_folder' => 2]);
        self::assertCount(2, $statements);

        foreach ($this->dataOf($this->document('/cl-folders?fields[cl-folders]=imports&relatedQuery[imports][sort]=-name')) as $resource) {
            $relationship = $this->at($resource, 'relationships', 'imports');
            self::assertIsArray($relationship);
            self::assertArrayNotHasKey('data', $relationship);
        }
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function windowingALoadedCollectionRunsNoMoreQueriesThanRenderingItsFirstPage(): void
    {
        $plain = $this->countQueries('/cl-folders?fields[cl-folders]=imports');

        self::assertSame($plain, $this->countQueries('/cl-folders?fields[cl-folders]=imports&relatedQuery[imports][sort]=-name'));
        self::assertSame($plain, $this->countQueries('/cl-folders?fields[cl-folders]=imports&relatedQuery[imports][filter][name]=Import%204'));
    }

    /**
     * The queries `$path` runs with the folders' imports fetch-joined.
     */
    private function countQueries(string $path): int
    {
        $logger = $this->logger();
        $logger->reset();
        PreloadFolderImportsExtension::$enabled = true;
        try {
            $this->document($path);
        } finally {
            PreloadFolderImportsExtension::$enabled = false;
        }

        return $logger->queryCount();
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function withCountReusesTheValuesTheIncludeRead(): void
    {
        $this->assertQueries('/cl-imports?withCount=reviewers&fields[cl-imports]=reviewers', ['cl_import' => 2, 'cl_user' => 1]);
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aWithheldRelationLoadsOnlyTheReadableTargets(): void
    {
        $statements = $this->assertQueries('/cl-imports?include=secret&fields[cl-imports]=secret', ['cl_import' => 2, 'cl_user' => 1]);

        self::assertSame(5, \substr_count($statements[2], '?'));
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aLazyComputedRelationRendersLinksOnlyAndNeverRunsItsClosure(): void
    {
        $folder = $this->at($this->document('/cl-folders/1'), 'data', 'relationships');
        $folders = $this->dataOf($this->document('/cl-folders'));
        self::assertCount(3, $folders);

        foreach ([$folder, ...\array_map(fn(mixed $resource): mixed => $this->at($resource, 'relationships'), $folders)] as $relationships) {
            foreach (['recent', 'keeper'] as $relation) {
                $relationship = $this->at($relationships, $relation);
                self::assertIsArray($relationship);
                self::assertArrayNotHasKey('data', $relationship, $relation);
                self::assertArrayHasKey('links', $relationship, $relation);
            }
        }
        self::assertSame(0, ClCalls::of('recent'));
        self::assertSame(0, ClCalls::of('keeper'));
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function anIncludeOrARelatedReadRunsALazyComputedRelation(): void
    {
        $included = $this->document('/cl-folders/1?include=recent,keeper');
        self::assertSame(['1', '4'], $this->memberIds($this->at($included, 'data', 'relationships', 'recent', 'data')));
        self::assertSame('cl-users', $this->at($included, 'data', 'relationships', 'keeper', 'data', 'type'));
        self::assertSame(1, ClCalls::of('recent'));
        self::assertSame(1, ClCalls::of('keeper'));

        self::assertSame(['1', '4'], $this->memberIds($this->at($this->document('/cl-folders/1/recent'), 'data')));
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aComputedRelationWithNoLinksAlwaysRendersItsData(): void
    {
        $unlinked = $this->at($this->document('/cl-folders/1'), 'data', 'relationships', 'unlinked');

        self::assertIsArray($unlinked);
        self::assertArrayNotHasKey('links', $unlinked);
        self::assertSame(['1', '4'], $this->memberIds($unlinked['data'] ?? null));
        self::assertSame(1, ClCalls::of('unlinked'));
    }

    /**
     * Asserts the SELECT statements `$path` runs, counted per table, and returns them.
     *
     * @param array<string, int> $expected
     *
     * @return list<string>
     */
    private function assertQueries(string $path, array $expected): array
    {
        $logger = $this->logger();
        $logger->reset();

        $this->document($path);

        $statements = $logger->statements();
        $counts = [];
        foreach ($statements as $sql) {
            if (\preg_match('/\bfrom (\w+)/i', $sql, $match) === 1 && \str_starts_with(\strtolower(\ltrim($sql)), 'select')) {
                $counts[$match[1]] = ($counts[$match[1]] ?? 0) + 1;
            }
        }
        \ksort($counts);
        \ksort($expected);
        self::assertSame($expected, $counts, \implode("\n", $statements));
        self::assertSame(\array_sum($expected), $logger->queryCount(), \implode("\n", $statements));

        return $statements;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function logger(): QueryCountingLogger
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);

        return $logger;
    }
}
