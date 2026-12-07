<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Query;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineExtensionInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionContext;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The access scope of `favorites`: a private favorite is shown to its own user alone.
 * The admin server reads favorites from this server as a remote type, with the caller's
 * forwarded token, so the same rule applies to what it includes.
 */
final class PrivateFavoritesExtension implements DoctrineExtensionInterface
{
    public function __construct(private readonly Security $security) {}

    public function supports(string $type): bool
    {
        return $type === 'favorites';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        $alias = $builder->getRootAliases()[0]
            ?? throw new \LogicException('The builder arrived without a root alias.');

        $user = $this->security->getUser();
        if ($user === null) {
            return $builder->andWhere(\sprintf('%s.private = false', $alias));
        }

        return $builder
            ->andWhere(\sprintf(
                '%1$s.private = false OR %1$s.user IN (SELECT private_favorite_owner.id FROM %2$s private_favorite_owner WHERE private_favorite_owner.email = :private_favorite_owner)',
                $alias,
                User::class,
            ))
            ->setParameter('private_favorite_owner', $user->getUserIdentifier());
    }
}
