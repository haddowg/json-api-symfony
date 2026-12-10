<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider\Doctrine;

/**
 * Which of a list read's queries a {@see DoctrineExtensionInterface} is applied to.
 *
 * A list read runs in two queries. The {@see Ids} query picks the rows: it carries the
 * filters, the sort, the access scopes and the window, and selects only each row's id
 * and the values its order needs. The {@see Load} query then loads the rows of those ids,
 * with no filter, sort or window of its own. Extensions run on both, so a scope holds on
 * each and an extension that ignores the phase stays correct.
 *
 * Branch on it to save work. A fetch-join that preloads an association the document
 * renders belongs on the load query. On the ids query its selected columns are dropped
 * anyway, and a join to a to-many association makes that query select `DISTINCT` rows.
 *
 *     if ($context->phase === ExtensionPhase::Ids) {
 *         return $builder;
 *     }
 *
 *     return $builder->leftJoin($root . '.genre', $alias)->addSelect($alias);
 *
 * A costly scope can likewise skip the load query, whose ids the ids query already
 * scoped. Every other query is {@see Combined}.
 */
enum ExtensionPhase
{
    /**
     * One query both picks the rows and loads them: a single-resource fetch, a to-one
     * load by the ids read off its parents, a subquery that scopes a relation, or the
     * query a custom action's handler builds.
     */
    case Combined;

    /**
     * The query that picks a page or a batch of rows and their order, selecting only ids
     * and the values the order needs. A `COUNT` of the collection is taken from it.
     */
    case Ids;

    /**
     * The query that loads the rows an ids query picked, by id, with no filter, sort or
     * window. The rows come back in the order the ids query gave them.
     */
    case Load;
}
