<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Through\Doctrine;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineExtensionInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionContext;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionPhase;

/**
 * Leaves the leads a test names out of the load query only, as if they were deleted
 * after the ids query read them. With none named it supports no type.
 */
final class GoneOnLoadThrLeadExtension implements DoctrineExtensionInterface
{
    /**
     * @var list<int>
     */
    public static array $gone = [];

    public function supports(string $type): bool
    {
        return self::$gone !== [] && $type === 'thrLeads';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        if ($context->phase !== ExtensionPhase::Load) {
            return $builder;
        }

        $alias = $builder->getRootAliases()[0];

        return $builder->andWhere(\sprintf('%s.id NOT IN (:thr_gone_on_load)', $alias))->setParameter('thr_gone_on_load', self::$gone);
    }
}
