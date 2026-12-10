<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Doctrine;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineExtensionInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionContext;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionPhase;
use haddowg\JsonApiBundle\DataProvider\Doctrine\QueryPurpose;

/**
 * Fetch-joins each comment's featured article on every related load of `comments`
 * (`FetchRelatedCollection`), whatever the phase, while a test switches it on, and
 * records the purpose and phase of each query it sees. Switched off it supports no
 * type, so the kernel's other suites never see it.
 */
final class CommentFeaturedArticleFetchJoinExtension implements DoctrineExtensionInterface
{
    public static bool $enabled = false;

    /**
     * @var list<array{QueryPurpose, ExtensionPhase}>
     */
    public static array $seen = [];

    public function supports(string $type): bool
    {
        return self::$enabled && $type === 'comments';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        self::$seen[] = [$context->purpose, $context->phase];

        if ($context->purpose !== QueryPurpose::FetchRelatedCollection) {
            return $builder;
        }

        $root = $builder->getRootAliases()[0]
            ?? throw new \LogicException('The builder arrived without a root alias.');
        $alias = $context->uniqueAlias('featured');

        return $builder->leftJoin(\sprintf('%s.featuredArticle', $root), $alias)->addSelect($alias);
    }
}
