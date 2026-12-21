<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineExtensionInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionContext;

/**
 * Hides the artist and the venue named `Hidden`, so `ak-artists` and `ak-venues` are
 * scoped types.
 */
final class AkHiddenArtistsExtension implements DoctrineExtensionInterface
{
    public function supports(string $type): bool
    {
        return $type === 'ak-artists' || $type === 'ak-venues';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        $alias = $builder->getRootAliases()[0]
            ?? throw new \LogicException('The builder arrived without a root alias.');

        return $builder->andWhere(\sprintf("%s.name <> 'Hidden'", $alias));
    }
}
