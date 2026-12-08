<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use Doctrine\ORM\EntityManagerInterface;

final class DoctrineClLookup implements ClLookup
{
    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    public function user(int $id): ?object
    {
        return $this->entityManager->getReference(ClUser::class, $id);
    }

    public function team(int $id): ?object
    {
        return $this->entityManager->getReference(ClTeam::class, $id);
    }

    public function badge(int $userId, string $code): ?object
    {
        return $this->entityManager->getReference(ClBadge::class, ['userId' => $userId, 'code' => $code]);
    }
}
