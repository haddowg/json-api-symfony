<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\WriteNarrowing\WnFixtures;
use haddowg\JsonApiBundle\Tests\Functional\App\WriteNarrowing\WriteNarrowingDoctrineTestKernel;

final class DoctrineWriteNarrowingTest extends WriteNarrowingConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return WriteNarrowingDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        foreach (WnFixtures::tasks() as $task) {
            $entityManager->persist($task);
        }
        $entityManager->flush();
        $entityManager->clear();
    }
}
