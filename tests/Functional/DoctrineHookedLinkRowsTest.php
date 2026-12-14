<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\HookedRowsMtmDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\MtmFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\MtmUser;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Test;

class DoctrineHookedLinkRowsTest extends HookedLinkRowsConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return HookedRowsMtmDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = $this->entityManager();
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        foreach (MtmFixtures::graph() as $items) {
            foreach ($items as $item) {
                $entityManager->persist($item);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    protected function storedCompanies(int $user): array
    {
        $this->entityManager()->clear();

        return $this->entityManager()->find(MtmUser::class, $user)?->companyKeys() ?? [];
    }

    protected function storedPositions(int $user): array
    {
        $positions = [];
        foreach ($this->entityManager()->getConnection()->fetchAllAssociative('SELECT companyType, companyId, position FROM mtm_user_company WHERE user_id = ? ORDER BY position', [$user]) as $row) {
            $type = $row['companyType'] ?? null;
            $id = $row['companyId'] ?? null;
            self::assertTrue(\is_scalar($type) && \is_scalar($id));
            $positions[$type . ':' . $id] = \is_numeric($row['position'] ?? null) ? (int) $row['position'] : null;
        }

        return $positions;
    }

    protected function storeCompany(int $user, string $type, int $id): void
    {
        $this->entityManager()->getConnection()->insert('mtm_user_company', ['user_id' => $user, 'companyType' => $type, 'companyId' => $id]);
    }

    protected function assertSnapshot(array $expected, ?array $snapshot): void
    {
        // Nothing flushed the hook's change before the update hook ran, so the collection's
        // snapshot still holds the rows as loaded.
        self::assertSame($expected, $snapshot);
    }

    #[Test]
    public function theMorphFilterRunsInTheListQuery(): void
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $logger->reset();

        $this->get('/users?filter[company][type]=advertisers&filter[company][id]=2');

        $lists = \array_values(\array_filter(
            $logger->statements(),
            static fn(string $sql): bool => \preg_match('/^\s*select .* from mtm_user\b/is', $sql) === 1 && \str_contains($sql, 'mtm_user_company'),
        ));
        self::assertNotSame([], $lists, \implode("\n", $logger->statements()));
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
