<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrFixtures;

/**
 * Creates and seeds the database a Doctrine inverse-rows kernel reads.
 *
 * @phpstan-require-extends JsonApiFunctionalTestCase
 */
trait SeedsInverseRows
{
    protected function afterBoot(): void
    {
        $entityManager = $this->entityManager();
        $tool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $connection = $entityManager->getConnection();
        $tool->dropSchema($metadata);
        // Without the foreign keys, so a row can outlive its playlist.
        foreach ($tool->getCreateSchemaSql($metadata) as $sql) {
            if (!\str_starts_with($sql, 'ALTER TABLE')) {
                $connection->executeStatement($sql);
            }
        }

        foreach (IrFixtures::graph() as $items) {
            foreach ($items as $item) {
                $entityManager->persist($item);
            }
        }
        $entityManager->flush();
        $entityManager->clear();

        // Rows whose playlist is gone, the first with a lower id than any other.
        foreach ([[1, 999], [98, 999], [99, null]] as [$id, $playlist]) {
            $connection->insert('ir_playlist_item', ['id' => $id, 'playlist_id' => $playlist, 'itemType' => 'track', 'itemId' => '1', 'position' => 0]);
        }
    }

    protected function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
