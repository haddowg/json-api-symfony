<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * A provider that can render a to-one's linkage from a projection of the related type's
 * id column rather than its loaded rows.
 *
 * A related type whose `Id` reads an alternate key can't render its wire id from a
 * reference holding only the primary key, so its linkage would load each target. The
 * bundle asks for the page's linkage through this interface instead, when the document
 * neither includes the relation nor reads the targets past their ids: no `on()` hop, no
 * `identifierMeta()` resolver, no read gate and no resource meta on the related type.
 */
interface ProjectsLinkageInterface
{
    /**
     * The wire id of each parent's `$relation` target of `$relatedType`, keyed by the
     * parent's {@see \spl_object_id()}: `null` for a parent whose relation is empty or
     * whose target the type's scope hides. `null` instead of a map when this provider
     * doesn't project the relation, so the bundle loads its targets as before.
     *
     * @param list<object> $parents
     *
     * @return array<int, string|null>|null
     */
    public function projectToOneLinkage(string $parentType, array $parents, RelationInterface $relation, string $relatedType, JsonApiRequestInterface $request): ?array;
}
