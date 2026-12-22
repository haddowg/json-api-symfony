<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\WindowInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;

/**
 * Everything a {@see DataProviderInterface} needs to answer a collection fetch,
 * resolved by the {@see \haddowg\JsonApiBundle\Operation\CrudOperationHandler}
 * from the operation and the resource declaration so providers stay decoupled
 * from core's `AbstractResource` API:
 *
 * - {@see $queryParameters} — the request's parsed query-parameter groups;
 * - {@see $filters} / {@see $sorts} — the **declared** vocabularies the
 *   requested `filter[…]`/`sort` keys are matched against (the resource's
 *   `allFilters()` / `allSorts()`, filter and sort families included); execution
 *   stays in the provider's handlers;
 * - {@see $defaultSort} — the resource's `defaultSort()` directives, applied by
 *   the {@see CriteriaApplier} **only when the request carries no `sort`**; an
 *   explicit `?sort=` overrides it entirely. Each directive's sort must be one of
 *   the declared {@see $sorts} (validated by the applier exactly as a requested
 *   sort is), so a default flows through the provider's sort handler on the same
 *   path. A default order keeps an otherwise unsorted collection — and its
 *   pagination window — deterministic (core docs/sorts.md);
 * - {@see $window} — the pagination fetch window to push down to the store, or
 *   `null` for an unpaginated fetch. Carried as the polymorphic
 *   {@see WindowInterface}; a provider narrows to the concrete window types it
 *   can execute (count-based providers handle
 *   {@see \haddowg\JsonApi\Pagination\OffsetWindow}).
 * - {@see $aliasOf} — a **bundle-only** routing hint (no core change), mapping a
 *   filter/sort directive KEY to a non-root query alias the {@see CriteriaApplier}
 *   applies it on, so a single criteria can carry vocabulary spanning more than one
 *   alias of the same query. A key absent from the map resolves to the query's root
 *   alias, so the default `[]` keeps every directive on the root — exactly the
 *   single-alias behaviour every path had before. It is populated ONLY on the
 *   Doctrine pivot related-collection path (the pivot keys → the `pivot` join
 *   alias, see {@see RelationCriteriaFactory}); it is empty on every other Doctrine
 *   path and on EVERY in-memory path, so the alias-aware branches are provably inert
 *   off the pivot path.
 * - {@see $wantsCount} — whether the handler resolved a `COUNT` for this windowed
 *   fetch: `true` when the paginator's `withCount()` author opt-in flipped it, or
 *   when `?withCount=_self_` was requested under a `countable()` resource/relation.
 *   The provider issues the `COUNT` (the count-based page with
 *   `meta.page.total`/`links.last`) iff `true`, else fetches count-free (the
 *   window+1 probe → `hasMore`, no total). Defaulted `false` so every existing
 *   construction site stays count-free unless the handler explicitly asks for a
 *   count.
 * - {@see $request} — the request the fetch answers, which a sort or filter family
 *   needs to resolve a requested key (core's `SortMatcher` and `FilterMatcher`). `null`
 *   for a programmatic fetch with no request, where matching a family key is a server
 *   error.
 * - {@see $paths} resolves each matched filter's traversal path against the type the
 *   filters run against, so a path ending on a relationship compares the related id.
 *   `null` leaves every path read as ending on a field.
 */
final readonly class CollectionCriteria
{
    /**
     * @param list<FilterInterface>     $filters     the filter vocabulary declared for the type
     * @param list<SortInterface>       $sorts       the sort vocabulary declared for the type
     * @param list<SortDirective>       $defaultSort the resource's default sort order, applied when no `sort` is requested
     * @param array<string, string>     $aliasOf     directive KEY → target query alias; an absent key resolves to the root alias (bundle-only, empty off the Doctrine pivot path)
     * @param bool                      $wantsCount  whether the provider should run the `COUNT` for this windowed fetch (author/client opt-in; default false = count-free)
     * @param ?JsonApiRequestInterface  $request     the request the fetch answers, passed to the sort and filter matchers so a family can resolve a key
     * @param ?FilterPaths              $paths       resolves each matched filter's traversal path against the type the filters run against
     * @param bool                      $identifiersOnly whether the caller renders only the members' identifiers, so a provider may return {@see \haddowg\JsonApi\Schema\Relationship\IdentifiedMember} values instead of loading rows
     */
    public function __construct(
        public QueryParameters $queryParameters,
        public array $filters = [],
        public array $sorts = [],
        public ?WindowInterface $window = null,
        public array $defaultSort = [],
        public array $aliasOf = [],
        public bool $wantsCount = false,
        public ?JsonApiRequestInterface $request = null,
        public ?FilterPaths $paths = null,
        public bool $identifiersOnly = false,
    ) {}

    /**
     * This criteria, saying whether the caller renders only the members' identifiers.
     */
    public function withIdentifiersOnly(bool $identifiersOnly): self
    {
        return new self($this->queryParameters, $this->filters, $this->sorts, $this->window, $this->defaultSort, $this->aliasOf, $this->wantsCount, $this->request, $this->paths, $identifiersOnly);
    }
}
