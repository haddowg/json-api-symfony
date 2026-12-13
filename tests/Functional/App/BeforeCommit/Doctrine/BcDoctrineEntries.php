<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcEntries;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcEntry;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcParent;

/**
 * Counts in the database, so it sees only what the request has flushed.
 */
final readonly class BcDoctrineEntries implements BcEntries
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function mainCount(BcParent $parent): int
    {
        $count = $this->entityManager->createQuery('SELECT COUNT(e.id) FROM ' . BcEntry::class . " e WHERE e.parent = :parent AND e.kind = 'main'")
            ->setParameter('parent', $parent)
            ->getSingleScalarResult();

        return \is_numeric($count) ? (int) $count : -1;
    }
}
