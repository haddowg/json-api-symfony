<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use haddowg\JsonApi\Request\JsonApiRequestInterface;

/**
 * The related type's query extensions, applied to a batched related read the way the
 * related endpoint applies them: on the related entity under
 * {@see QueryPurpose::FetchRelatedCollection} in the {@see ExtensionPhase::Ids} query
 * that picks the rows, and again in the {@see ExtensionPhase::Load} query that loads the
 * related rows by id: under the same purpose, except the join-table (pair) shape's load,
 * which reports {@see QueryPurpose::IncludeHydration}.
 *
 * @internal
 */
final readonly class RelatedExtensions
{
    /**
     * @param list<DoctrineExtensionInterface> $extensions the extensions that support `$relatedType`
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private array $extensions,
        private string $relatedType,
        private ?JsonApiRequestInterface $request,
    ) {}

    public function isEmpty(): bool
    {
        return $this->extensions === [];
    }

    /**
     * Narrows `$builder`'s related entity, reached under `$relatedAlias`. When the query
     * roots on the related entity the extensions apply to it directly. Otherwise
     * (`$pairRelatedClass` names the related class of a query rooted on the parent) they
     * apply to a related-rooted subquery, and the related ids are kept to its rows.
     *
     * @param class-string|null $pairRelatedClass
     */
    public function scope(QueryBuilder $builder, string $relatedAlias, ?string $pairRelatedClass = null): QueryBuilder
    {
        if ($this->extensions === []) {
            return $builder;
        }

        if ($pairRelatedClass === null) {
            $context = new ExtensionContext($this->relatedType, QueryPurpose::FetchRelatedCollection, $this->request, aliases: ExtensionAliases::of($builder), phase: ExtensionPhase::Ids);
            foreach ($this->extensions as $extension) {
                $builder = $extension->apply($builder, $context);
            }

            return $builder;
        }

        $subAlias = 'jsonapi_ext_related';
        $relatedMetadata = $this->entityManager->getClassMetadata($pairRelatedClass);
        $sub = $this->entityManager
            ->getRepository($pairRelatedClass)
            ->createQueryBuilder($subAlias)
            ->select(DoctrineIdentifiers::path($relatedMetadata, $subAlias));

        $context = new ExtensionContext($this->relatedType, QueryPurpose::FetchRelatedCollection, $this->request, aliases: ExtensionAliases::share($builder, $sub), phase: ExtensionPhase::Ids);
        foreach ($this->extensions as $extension) {
            $sub = $extension->apply($sub, $context);
        }

        // The extensions bound their parameters on the subquery, but only the outer
        // builder executes the merged DQL, so they move onto it with their declared types.
        $merged = $builder->getParameters();
        foreach ($sub->getParameters() as $parameter) {
            $merged->add($parameter);
        }
        $builder->setParameters($merged);

        return $builder->andWhere($builder->expr()->in(
            DoctrineIdentifiers::path($relatedMetadata, $relatedAlias),
            $sub->getDQL(),
        ));
    }

    /**
     * Builds the query that loads the related rows by id: a fresh builder rooted on
     * `$relatedClass` under `$alias`, with the extensions applied for `$purpose`, the
     * purpose the read's ids query reported or {@see QueryPurpose::IncludeHydration} for
     * the pair shape's load.
     *
     * @param class-string $relatedClass
     *
     * @return \Closure(): QueryBuilder
     */
    public function loader(string $relatedClass, QueryPurpose $purpose, string $alias): \Closure
    {
        return function () use ($relatedClass, $purpose, $alias): QueryBuilder {
            $loader = $this->entityManager->getRepository($relatedClass)->createQueryBuilder($alias);
            $context = new ExtensionContext($this->relatedType, $purpose, $this->request, aliases: ExtensionAliases::of($loader), phase: ExtensionPhase::Load);
            foreach ($this->extensions as $extension) {
                $loader = $extension->apply($loader, $context);
            }

            return $loader;
        };
    }
}
