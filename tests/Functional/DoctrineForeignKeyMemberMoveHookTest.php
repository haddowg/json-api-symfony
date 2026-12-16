<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\ForeignKeySeed;
use haddowg\JsonApiBundle\Tests\Functional\App\MemberMove\MemberMoveDoctrineTestKernel;

final class DoctrineForeignKeyMemberMoveHookTest extends ForeignKeyMemberMoveHookConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return MemberMoveDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        parent::afterBoot();

        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        foreach (ForeignKeySeed::build() as $rows) {
            foreach ($rows as $row) {
                $entityManager->persist($row);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }
}
