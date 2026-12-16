<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\Doctrine\MrDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\MrSeed;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see MemberMoveRuleConformanceTestCase} on Doctrine, plus `stock`, the inverse side of a
 * one-to-many the persister writes and reports moves for. Shelf 1 stocks book 1.
 */
final class DoctrineMemberMoveRuleTest extends MemberMoveRuleConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return MrDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        parent::afterBoot();

        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        // Persisted in seed order, so each row takes the id the in-memory seed gives it.
        foreach (MrSeed::build() as $rows) {
            foreach ($rows as $row) {
                $entityManager->persist($row);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    protected function alsoOffering(): array
    {
        return ['PATCH /mr-shelves/{id}/relationships/stock', 'POST /mr-shelves/{id}/relationships/stock'];
    }

    #[Test]
    public function aRelationThePersisterWritesIsRefusedThroughItsMappedToOne(): void
    {
        $endpoint = $this->handle('/mr-shelves/2/relationships/stock', 'POST', ['data' => [$this->book('2'), $this->book('1')]]);
        self::assertSame(403, $endpoint->getStatusCode(), (string) $endpoint->getContent());
        self::assertSame([[self::CODE, '/data/0'], [self::CODE, '/data/1']], $this->errors($endpoint));

        $update = $this->handle('/mr-shelves/2', 'PATCH', ['data' => ['type' => 'mr-shelves', 'id' => '2', 'relationships' => ['stock' => ['data' => [$this->book('1')]]]]]);
        self::assertSame(403, $update->getStatusCode(), (string) $update->getContent());
        self::assertSame([[self::CODE, '/data/relationships/stock/data/0']], $this->errors($update));

        $create = $this->handle('/mr-shelves', 'POST', ['data' => ['type' => 'mr-shelves', 'attributes' => ['name' => 'Green'], 'relationships' => ['stock' => ['data' => [$this->book('1')]]]]]);
        self::assertSame(403, $create->getStatusCode(), (string) $create->getContent());
        self::assertSame([[self::CODE, '/data/relationships/stock/data/0']], $this->errors($create));

        self::assertSame(['1'], $this->members('1', 'stock'));
    }
}
