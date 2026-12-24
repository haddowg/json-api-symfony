<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineExtensionInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionContext;

/**
 * Leaves hidden mixtapes and shelves out of every read.
 */
final class IeHiddenExtension implements DoctrineExtensionInterface
{
    public function supports(string $type): bool
    {
        return $type === 'mixtapes' || $type === 'shelves';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        $alias = $builder->getRootAliases()[0] ?? throw new \LogicException('The builder arrived without a root alias.');

        return $builder->andWhere(\sprintf('%s.hidden = :ie_hidden', $alias))->setParameter('ie_hidden', false, 'boolean');
    }
}
