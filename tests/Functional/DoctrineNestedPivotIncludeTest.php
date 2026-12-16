<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\ComputedPivot\CpDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\ComputedPivot\CpFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The nested pivot include conformance on Doctrine, plus `staff`, whose stored `shift` and
 * `note` columns come from its association entity, read once per include level.
 */
final class DoctrineNestedPivotIncludeTest extends NestedPivotIncludeConformanceTestCase
{
    private const array REDS_STAFF = ['1' => ['shift' => 2, 'note' => 'EARLY', 'role' => 'Reds:Ada'], '2' => ['shift' => 5, 'note' => 'LATE', 'role' => 'Reds:Grace']];
    private const array BLUES_STAFF = ['3' => ['shift' => 4, 'note' => null, 'role' => 'Blues:Linus']];

    protected static function getKernelClass(): string
    {
        return CpDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        foreach (CpFixtures::graph() as $entities) {
            foreach ($entities as $entity) {
                $entityManager->persist($entity);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aStoredPivotReachedThroughANestedIncludeRendersItsColumns(): void
    {
        $document = $this->get('/cp-ships?include=crew.staff');

        self::assertSame(self::REDS_STAFF, $this->pivots($this->includedLinkage($document, 'cp-crews', '1', 'staff')));
        self::assertSame(self::BLUES_STAFF, $this->pivots($this->includedLinkage($document, 'cp-crews', '2', 'staff')));
        self::assertSame(self::REDS_STAFF + self::BLUES_STAFF, $this->includedPivots($document, 'cp-members'));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aStoredPivotTwoIncludesDeepRendersItsColumns(): void
    {
        $document = $this->get('/cp-fleets/1?include=ships.crew.staff,flagship.crew.staff');

        self::assertSame(self::REDS_STAFF, $this->pivots($this->includedLinkage($document, 'cp-crews', '1', 'staff')));
        self::assertSame(self::BLUES_STAFF, $this->pivots($this->includedLinkage($document, 'cp-crews', '2', 'staff')));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aNestedStoredPivotIsReadOncePerLevelNotOncePerCrew(): void
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $logger->reset();

        $this->get('/cp-ships?include=crew.staff');

        $pivotReads = \array_values(\array_filter(
            $logger->statements(),
            static fn(string $sql): bool => \str_contains($sql, 'cp_shift'),
        ));
        self::assertNotEmpty($pivotReads);
        foreach ($pivotReads as $sql) {
            self::assertDoesNotMatchRegularExpression('/crew_id\s*=\s*\?/', $sql, \implode("\n", $logger->statements()));
        }
        self::assertLessThanOrEqual(2, \count($pivotReads), \implode("\n", $pivotReads));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aStoredPivotLinkageRenderedWithoutAnIncludeRendersItsColumns(): void
    {
        $document = $this->get('/cp-crews/1?include=members');
        self::assertSame(self::REDS_STAFF, $this->pivots($this->linkage($document, 'staff')));

        $document = $this->get('/cp-ships?include=crew');
        self::assertSame(self::REDS_STAFF, $this->pivots($this->includedLinkage($document, 'cp-crews', '1', 'staff')));
        self::assertSame(self::BLUES_STAFF, $this->pivots($this->includedLinkage($document, 'cp-crews', '2', 'staff')));

        $document = $this->get('/cp-crews');
        self::assertSame(self::REDS_STAFF, $this->pivots($this->dataLinkage($document, 'cp-crews', '1', 'staff')));
        self::assertSame(self::BLUES_STAFF, $this->pivots($this->dataLinkage($document, 'cp-crews', '2', 'staff')));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aStoredPivotLinkageRenderedWithoutAnIncludeIsReadOncePerLevel(): void
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);

        foreach (['/cp-crews', '/cp-ships?include=crew'] as $path) {
            $logger->reset();
            $this->get($path);

            $pivotReads = \array_values(\array_filter(
                $logger->statements(),
                static fn(string $sql): bool => \str_contains($sql, 'cp_shift'),
            ));
            self::assertNotEmpty($pivotReads, $path);
            foreach ($pivotReads as $sql) {
                self::assertDoesNotMatchRegularExpression('/crew_id\s*=\s*\?/', $sql, $path . "\n" . \implode("\n", $logger->statements()));
            }
            self::assertLessThanOrEqual(2, \count($pivotReads), $path . "\n" . \implode("\n", $pivotReads));
        }
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aStoredPivotRelationNothingAsksForRendersLinksOnlyAndReadsNoRow(): void
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);

        foreach (['/cp-crews?fields[cp-crews]=roster', '/cp-crews/1?fields[cp-crews]=roster', '/cp-ships?include=crew&fields[cp-crews]=roster'] as $path) {
            $logger->reset();
            $document = $this->get($path);

            self::assertSame(0, $this->rosterLinkages($document), $path);
            self::assertSame([], \array_values(\array_filter(
                $logger->statements(),
                static fn(string $sql): bool => \str_contains($sql, 'cp_shift'),
            )), $path);
        }

        self::assertSame(0, $this->rosterLinkages($this->action('/cp-crews/2/-actions/muster')));
        self::assertSame(0, $this->rosterLinkages(['data' => $this->atomicResult(['op' => 'update', 'ref' => ['type' => 'cp-crews', 'id' => '2'], 'data' => [
            'type' => 'cp-crews',
            'id' => '2',
            'attributes' => ['name' => 'Navy'],
        ]])['data'] ?? null]));

        // Asked for, it renders with its pivot, and its endpoints serve it either way.
        self::assertSame(self::REDS_STAFF, $this->pivots($this->linkage($this->get('/cp-crews/1?include=roster'), 'roster')));
        self::assertSame(self::REDS_STAFF, $this->pivots($this->get('/cp-crews/1/roster')));
        self::assertSame(self::REDS_STAFF, $this->pivots($this->get('/cp-crews/1/relationships/roster')));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anOperationThatSetsAStoredPivotRelationRendersItsLinkage(): void
    {
        $result = $this->atomicResult(['op' => 'add', 'data' => [
            'type' => 'cp-crews',
            'id' => '8',
            'attributes' => ['name' => 'Golds'],
            'relationships' => ['roster' => ['data' => [['type' => 'cp-members', 'id' => '2', 'meta' => ['pivot' => ['shift' => 3]]]]]],
        ]]);

        self::assertSame(['2' => ['shift' => 3, 'note' => null, 'role' => 'Golds:Grace']], $this->pivots($this->linkage(['data' => $result['data'] ?? null], 'roster')));
    }

    /**
     * How many `roster` relationships in the document render `data`. Every one must
     * render its links.
     *
     * @param array<array-key, mixed> $document
     */
    private function rosterLinkages(array $document): int
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);
        $resources = \array_is_list($data) ? $data : [$data];
        $included = $document['included'] ?? [];
        self::assertIsArray($included);

        $seen = 0;
        $rendered = 0;
        foreach ([...$resources, ...$included] as $resource) {
            self::assertIsArray($resource);
            if (($resource['type'] ?? null) !== 'cp-crews') {
                continue;
            }
            $relationships = $resource['relationships'] ?? null;
            self::assertIsArray($relationships);
            $roster = $relationships['roster'] ?? null;
            self::assertIsArray($roster);
            self::assertArrayHasKey('links', $roster);
            ++$seen;
            $rendered += \array_key_exists('data', $roster) ? 1 : 0;
        }
        self::assertGreaterThan(0, $seen);

        return $rendered;
    }
}
