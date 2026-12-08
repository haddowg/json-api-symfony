<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineExtensionInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionContext;
use haddowg\JsonApiBundle\DataProvider\Doctrine\QueryPurpose;

/**
 * Fetch-joins each folder's imports into the folder page while a test switches it on, so
 * the collection is initialised and its linkage renders.
 */
final class PreloadFolderImportsExtension implements DoctrineExtensionInterface
{
    public static bool $enabled = false;

    public function supports(string $type): bool
    {
        return $type === 'cl-folders';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        if (!self::$enabled || $context->purpose !== QueryPurpose::FetchCollection) {
            return $builder;
        }

        $root = $builder->getRootAliases()[0]
            ?? throw new \LogicException('The builder arrived without a root alias.');
        $alias = $context->uniqueAlias('imports');

        return $builder->leftJoin(\sprintf('%s.imports', $root), $alias)->addSelect($alias);
    }
}
