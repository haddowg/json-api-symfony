<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Server;

use haddowg\JsonApi\Exception\NoResourceRegistered;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\AbstractRelationValue;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Server\Server;

/**
 * Resolves a registered type's declarative metadata (its resource, its declared
 * relations) from a {@see Server}, tolerating a type that has **no**
 * {@see AbstractResource}: a bare serializer/hydrator pair registered through
 * core's {@see Server::registerSerializerHydrator()} declares no field inventory,
 * so it has no resource, no relations, no filter/sort vocabulary and no paginator.
 *
 * It collapses the
 * `try { $server->resourceFor($type) } catch (NoResourceRegistered)`
 * dance the generic CRUD engine would otherwise repeat at every
 * metadata-dependent call site into one resource-presence-aware lookup, so the
 * engine stays generic over both a full resource and a bare pair without per-type
 * branching — the capstone seam the bare-pair path plugs into.
 *
 * The {@see Server} is passed per call (it flows from the operation context, and
 * the architecture is multi-server-capable) rather than held; relations are sourced
 * resource-first then from that server's entries in the {@see RelationsRegistry}, so a
 * resource-less type that declared standalone relations resolves the same
 * way as a resource.
 */
final class TypeMetadataResolver
{
    public function __construct(private readonly RelationsRegistry $relations) {}

    /**
     * The resource registered for `$type`, or `null` when the type is a bare
     * serializer/hydrator pair (no field inventory). Never throws.
     */
    public function resourceFor(Server $server, string $type): ?AbstractResource
    {
        try {
            return $server->resourceFor($type);
        } catch (NoResourceRegistered) {
            return null;
        }
    }

    /**
     * The declared, non-hidden relation named `$name` on `$type`, resolved
     * resource-first (an {@see AbstractResource}'s own relations) then from the
     * standalone {@see RelationsRegistry} for a resource-less type — or `null` when
     * neither declares a relation of that name.
     */
    public function relationNamed(Server $server, string $type, string $name): ?RelationInterface
    {
        $relation = $this->resourceFor($server, $type)?->relationNamed($name);
        if ($relation !== null) {
            return $relation;
        }

        foreach ($this->standaloneRelations($server, $type) as $candidate) {
            if ($candidate->name() === $name) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The declared, non-hidden relation a `/{type}/{id}/{segment}` or
     * `/{type}/{id}/relationships/{segment}` URL addresses, or `null` when none does.
     *
     * The segment is matched against each relation's URI field name first (its name
     * unless `withUriFieldName()` set another), resource-first then standalone. When no
     * relation is served under it, the segment is tried as a relation name, so a client
     * still calling a renamed relation's old name-keyed URL keeps working; the links and
     * the OpenAPI document only name the URI field name.
     */
    public function relationAtUriSegment(Server $server, string $type, string $segment): ?RelationInterface
    {
        $relation = $this->resourceFor($server, $type)?->relationAtUriFieldName($segment);
        if ($relation !== null) {
            return $relation;
        }

        foreach ($this->standaloneRelations($server, $type) as $candidate) {
            $uriFieldName = $candidate instanceof AbstractRelationValue ? $candidate->uriFieldName() : $candidate->name();
            if ($uriFieldName === $segment) {
                return $candidate;
            }
        }

        return $this->relationNamed($server, $type, $segment);
    }

    /**
     * The declared relation named `$name` on `$type` **including hidden relations**,
     * resolved resource-first (an {@see AbstractResource}'s own field-inventory
     * relations, hidden or not) then from the standalone {@see RelationsRegistry} —
     * or `null` when neither declares a relation of that name.
     *
     * The hidden-inclusive twin of {@see relationNamed()} (and core's own
     * {@see AbstractResource::relationNamed()}, which both filter hidden out): the
     * eager-load executor resolves an `on()` attribute's backing relation here so a
     * `hidden()` "internal association" — the idiomatic backing for a flattened
     * attribute that never renders as a relationship — is still found and loaded.
     */
    public function relationNamedIncludingHidden(Server $server, string $type, string $name): ?RelationInterface
    {
        $relation = $this->resourceFor($server, $type)?->relationNamedIncludingHidden($name);
        if ($relation !== null) {
            return $relation;
        }

        foreach ($this->standaloneRelations($server, $type) as $candidate) {
            if ($candidate->name() === $name) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Every declared, non-hidden relation on `$type`, resolved resource-first (an
     * {@see AbstractResource}'s own field-inventory relations) then from the
     * standalone {@see RelationsRegistry} for a resource-less type — an empty list
     * when the type is a bare serializer/hydrator pair that declares neither.
     *
     * The single enumeration the include-preloader walks to decide what to
     * batch-load; it stays in this seam so the bare-pair path (no resource, no
     * field inventory) is tolerated without per-call-site branching.
     *
     * @return list<RelationInterface>
     */
    public function relationsFor(Server $server, string $type): array
    {
        $resource = $this->resourceFor($server, $type);
        if ($resource !== null) {
            $relations = [];
            foreach ($resource->allFields() as $field) {
                if ($field instanceof RelationInterface && !$field->isHidden()) {
                    $relations[] = $field;
                }
            }

            return $relations;
        }

        return $this->standaloneRelations($server, $type);
    }

    /**
     * Every declared relation on `$type`, hidden ones included, for a check that has to see
     * what a filter can reach.
     *
     * @return list<RelationInterface>
     */
    public function allRelationsFor(Server $server, string $type): array
    {
        $resource = $this->resourceFor($server, $type);

        return $resource === null
            ? $this->standaloneRelations($server, $type)
            : \array_values(\array_filter($resource->allFields(), static fn(FieldInterface $field): bool => $field instanceof RelationInterface));
    }

    /**
     * The relations a provider declares for a type with no resource, each inverse bound to
     * its forward relation on `$server`.
     *
     * @return list<RelationInterface>
     */
    private function standaloneRelations(Server $server, string $type): array
    {
        return $server->bindRelations($type, $this->relations->relationsFor($type, ServerName::of($server)) ?? []);
    }

    /**
     * The relations of `$type` a read of this request renders: {@see relationsFor()}
     * without the ones write-only for `$request`. A write-only relation never renders
     * its linkage, so the read path must not window, count, batch or pivot-query it,
     * and a `relatedQuery` path naming it is unknown. The write
     * path keeps using {@see relationsFor()}.
     *
     * @return list<RelationInterface>
     */
    public function readableRelationsFor(Server $server, string $type, JsonApiRequestInterface $request): array
    {
        return \array_values(\array_filter(
            $this->relationsFor($server, $type),
            static fn(RelationInterface $relation): bool => !$relation->isWriteOnlyFor($request),
        ));
    }
}
