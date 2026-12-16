<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use Doctrine\ORM\Query\Expr\Select;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineExtensionInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionContext;

/**
 * Fetch-joins what a book renders, on any query that selects the book alone and doesn't
 * group its rows. It never adds a select beside the ids or scalars another query reads.
 */
final class LbBookJoinsExtension implements DoctrineExtensionInterface
{
    public function supports(string $type): bool
    {
        return $type === 'lb-books';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        $root = $builder->getRootAliases()[0]
            ?? throw new \LogicException('The builder arrived without a root alias.');

        $select = $builder->getDQLPart('select');
        $selectsRootAlone = \is_array($select) && \count($select) === 1
            && $select[0] instanceof Select && $select[0]->getParts() === [$root];
        if (!$selectsRootAlone || $builder->getDQLPart('groupBy') !== [] || $builder->getDQLPart('having') !== null) {
            return $builder;
        }

        $cover = $context->uniqueAlias('book_cover');
        $address = $context->uniqueAlias('book_address');
        $country = $context->uniqueAlias('book_country');

        return $builder
            ->leftJoin($root . '.cover', $cover)->addSelect($cover)
            ->leftJoin($root . '.address', $address)->addSelect($address)
            ->leftJoin($address . '.country', $country)->addSelect($country);
    }
}
