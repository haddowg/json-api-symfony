<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection\Doctrine\RoDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection\RoFactory;

final class DoctrineReadOnlyRelationshipRejectionTest extends ReadOnlyRelationshipRejectionConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return RoDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        // One flush per note, so each takes the id the in-memory seed gives it.
        $notes = RoFactory::seed();
        $relations = [];
        foreach ($notes as $id => $note) {
            $relations[$id] = [$note->parent, $note->children->toArray()];
            $note->parent = null;
            $note->children->clear();
            $entityManager->persist($note);
            $entityManager->flush();
        }
        foreach ($notes as $id => $note) {
            $note->parent = $relations[$id][0];
            foreach ($relations[$id][1] as $child) {
                $note->children->add($child);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }
}
