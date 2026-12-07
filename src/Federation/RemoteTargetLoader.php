<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteSerializer;
use haddowg\JsonApi\Remote\TargetLoaderInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\DataProvider\FetchesByIdsInterface;
use haddowg\JsonApiBundle\Security\ReadableRows;

/**
 * Loads the targets of a remote resource's relations that its owner's answer didn't
 * include, through the provider of each target's type: a local type's own provider, which
 * is how an include path that leaves the owner and comes back loads, or the remote
 * provider for another remote type. One {@see FetchesByIdsInterface::fetchByIds()} per
 * call when the provider has it, else one `fetchOne()` per id, and a local row only when
 * its type's read gate admits the caller.
 *
 * The include walk loads these targets ahead of rendering; this covers a target the walk
 * didn't reach.
 */
final class RemoteTargetLoader implements TargetLoaderInterface
{
    /**
     * @param \Closure(): ?Server $server the server whose remote types this loader serves
     */
    public function __construct(
        private readonly DataProviderRegistry $providers,
        private readonly \Closure $server,
        private readonly ?ReadableRows $rows = null,
    ) {}

    public function loadTargets(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        $server = ($this->server)();
        if ($server === null || $ids === [] || !$server->hasSerializerFor($type) || !$this->providers->supportsType($type)) {
            return [];
        }

        $provider = $this->providers->forType($type);
        if ($provider instanceof FetchesByIdsInterface) {
            $rows = $provider->fetchByIds($type, $ids, $request);
        } else {
            $rows = [];
            foreach ($ids as $id) {
                $row = $provider->fetchOne($type, $id);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        $serializer = $server->serializerFor($type);
        $found = [];
        $remote = $serializer instanceof RemoteSerializer;
        foreach ($rows as $row) {
            if ($remote || $this->rows === null || $this->rows->allowsAs($row, $type)) {
                $found[$serializer->getId($row)] = $row;
            }
        }

        return $found;
    }
}
