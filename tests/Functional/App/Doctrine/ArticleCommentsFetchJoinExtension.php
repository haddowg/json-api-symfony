<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Doctrine;

use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineExtensionInterface;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionContext;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionPhase;
use haddowg\JsonApiBundle\DataProvider\Doctrine\QueryPurpose;

/**
 * Fetch-joins each article's comments, a to-many, on every query of an `articles` list
 * while a test switches it on, whatever the phase, and records the purpose and phase of
 * each query it sees. Switched off it supports no type, so the kernel's other suites
 * never see it.
 */
final class ArticleCommentsFetchJoinExtension implements DoctrineExtensionInterface
{
    public static bool $enabled = false;

    /**
     * Whether the ids query is also ordered by the joined comments' ids, which repeats an
     * article for each of its comments.
     */
    public static bool $orderByComment = false;

    /**
     * An article the load query leaves out, as if deleted after the ids query read it.
     */
    public static ?int $goneOnLoad = null;

    /**
     * @var list<array{QueryPurpose, ExtensionPhase}>
     */
    public static array $seen = [];

    public function supports(string $type): bool
    {
        return self::$enabled && $type === 'articles';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        self::$seen[] = [$context->purpose, $context->phase];

        if ($context->purpose !== QueryPurpose::FetchCollection) {
            return $builder;
        }

        $root = $builder->getRootAliases()[0]
            ?? throw new \LogicException('The builder arrived without a root alias.');
        $alias = $context->uniqueAlias('comments');

        $builder->leftJoin(\sprintf('%s.comments', $root), $alias)->addSelect($alias);
        if (self::$goneOnLoad !== null && $context->phase === ExtensionPhase::Load) {
            $builder->andWhere($root . '.id <> :gone_on_load')->setParameter('gone_on_load', self::$goneOnLoad);
        }
        if (self::$orderByComment && $context->phase === ExtensionPhase::Ids) {
            $builder->addOrderBy($alias . '.id', 'ASC')->addOrderBy($root . '.id', 'ASC');
        }

        return $builder;
    }
}
