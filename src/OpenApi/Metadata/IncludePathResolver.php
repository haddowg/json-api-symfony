<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\OpenApi\Metadata;

use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\DataProvider\Polymorphism;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;

/**
 * Derives the dotted `?include` paths a type advertises (the contract's
 * {@see \haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface::includablePaths()}),
 * by walking the relation graph from a root type — neither core nor the bundle
 * stores the resolved path set, so the metadata source derives it here.
 *
 * The walk honours every include safeguard so the advertised paths match what core
 * would actually accept:
 *  - **per-relation includability**: a relation with `cannotBeIncluded()` (i.e.
 *    `isIncludable()` false) contributes no path and is not descended through;
 *  - **max include depth**: the effective cap is the root resource's own
 *    `maxIncludeDepth()` when set, else the server default
 *    ({@see Server::maxIncludeDepth()}); a `null` cap is unlimited (the loop limit
 *    below still ends the walk);
 *  - **allow-list**: when the root resource declares a `getAllowedIncludePaths()`
 *    whitelist, only paths it permits (a path is permitted when it is a prefix of,
 *    or equal to, an allowed path) are advertised;
 *  - **exclude-list**: a path equal to, or below, one of the root resource's
 *    `getExcludedIncludePaths()` is neither advertised nor descended.
 *
 * Loops: the walk descends into a related type only while that type appears on the
 * current branch fewer than three times, the root counting as one, so a loop re-enters
 * a type at most twice. A self-referential `friends` relation under a cap of 5 gives
 * `friends`, `friends.friends` and `friends.friends.friends`; a cap of 2 gives the
 * first two.
 *
 * (Post-1.0 opportunity: core could expose a shared includable-path enumerator that
 * both this and core's `?include` validation consult. Kept bundle-side for 1.0 so no
 * reactive core surface is frozen at the tag — this walk is correct and self-contained.)
 *
 * @internal
 */
final class IncludePathResolver
{
    private const MAX_TYPE_APPEARANCES = 3;

    public function __construct(private readonly TypeMetadataResolver $types) {}

    /**
     * The includable dotted paths for `$type` on `$server`, as the primary type of
     * its own collection / read endpoints. Empty when the type has no includable
     * relations (or no resource).
     *
     * @return list<string>
     */
    public function pathsFor(Server $server, string $type): array
    {
        $resource = $this->types->resourceFor($server, $type);
        $maxDepth = $resource?->maxIncludeDepth() ?? $server->maxIncludeDepth();
        $allowList = $resource?->getAllowedIncludePaths();
        $excludeList = $resource?->getExcludedIncludePaths() ?? [];

        return $this->walk($server, $type, '', [$type], $maxDepth, $allowList, $excludeList);
    }

    /**
     * The includable dotted paths valid on a **related** endpoint
     * (`GET /{type}/{id}/{rel}`), scoped to the *related* type (not the parent): the
     * related resource is the primary data there, so the walk roots on it with its
     * own depth cap / allow-list. For a polymorphic relation the result is empty, a
     * `MorphTo` or `MorphToMany` over one type included, so the document does not
     * change when the relation gains a second type.
     *
     * @return list<string>
     */
    public function relatedPathsFor(Server $server, RelationInterface $relation): array
    {
        if (!Polymorphism::isMonomorphic($relation)) {
            return [];
        }

        return $this->pathsFor($server, $relation->relatedTypes()[0]);
    }

    /**
     * Depth-first walk of `$type`'s includable relations, accumulating dotted paths
     * under `$prefix`. `$branch` is the list of types on the current branch, the root
     * included (loop limit); `$maxDepth` is the effective cap; `$allowList` (when non-null)
     * filters paths to the root's whitelist; `$excludeList` prunes the root's excluded subtrees.
     *
     * @param list<string>      $branch
     * @param list<string>|null $allowList
     * @param list<string>      $excludeList
     *
     * @return list<string>
     */
    private function walk(Server $server, string $type, string $prefix, array $branch, ?int $maxDepth, ?array $allowList, array $excludeList): array
    {
        $depth = $prefix === '' ? 0 : \substr_count($prefix, '.') + 1;
        if ($maxDepth !== null && $depth >= $maxDepth) {
            return [];
        }

        $paths = [];
        foreach ($this->types->relationsFor($server, $type) as $relation) {
            if (!$relation->isIncludable()) {
                continue;
            }

            // The related type(s) must be serializable on THIS server. In a multi-server
            // setup a relation may point at a type registered only on another server
            // (e.g. `owner` → `users`, where `users` lives on the admin server): the
            // relation renders links-only here and an `?include` of it hydrates nothing,
            // so advertising the path would emit an include token — and a dead codegen
            // accessor — the server can never fulfil.
            if (!$this->relatedTypesSerializable($server, $relation)) {
                continue;
            }

            $path = $prefix === '' ? $relation->name() : $prefix . '.' . $relation->name();
            if (!$this->allowed($path, $allowList) || $this->excluded($path, $excludeList)) {
                continue;
            }

            $paths[] = $path;

            // Descend only into a monomorphic related type that appears on this branch fewer
            // than MAX_TYPE_APPEARANCES times. A polymorphic relation, even over one type,
            // is not descended.
            if (!Polymorphism::isMonomorphic($relation)) {
                continue;
            }

            $relatedType = $relation->relatedTypes()[0];
            if (\count(\array_keys($branch, $relatedType, true)) >= self::MAX_TYPE_APPEARANCES) {
                continue;
            }

            foreach ($this->walk($server, $relatedType, $path, [...$branch, $relatedType], $maxDepth, $allowList, $excludeList) as $nested) {
                $paths[] = $nested;
            }
        }

        return $paths;
    }

    /**
     * Whether every type the relation can resolve to is serializable (renderable) on
     * `$server` — the gate that keeps the projection from advertising an include the
     * server cannot hydrate. A monomorphic relation checks its single related type; a
     * polymorphic one requires **all** member types (an include reaching an
     * unrenderable member is a partial contract, so the whole path is pruned).
     */
    private function relatedTypesSerializable(Server $server, RelationInterface $relation): bool
    {
        $relatedTypes = $relation->relatedTypes();
        if ($relatedTypes === []) {
            return false;
        }

        foreach ($relatedTypes as $relatedType) {
            if (!$server->hasSerializerFor($relatedType)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether `$path` is permitted by the root resource's allow-list: always true
     * when there is no list; otherwise true when `$path` equals, or is a dotted
     * prefix of, any allowed path (so an intermediate hop on the way to a deeper
     * allowed path is itself advertised).
     *
     * @param list<string>|null $allowList
     */
    private function allowed(string $path, ?array $allowList): bool
    {
        if ($allowList === null) {
            return true;
        }

        foreach ($allowList as $allowed) {
            if ($allowed === $path || \str_starts_with($allowed, $path . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$path` is, or lies below, one of the root resource's excluded paths.
     *
     * @param list<string> $excludeList
     */
    private function excluded(string $path, array $excludeList): bool
    {
        foreach ($excludeList as $excluded) {
            if ($excluded === $path || \str_starts_with($path, $excluded . '.')) {
                return true;
            }
        }

        return false;
    }
}
