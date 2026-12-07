<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Federation;

use haddowg\JsonApi\Remote\RemoteRelationValidator;
use haddowg\JsonApi\Remote\RemoteSerializer;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\Server\ServerProvider;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * Runs core's {@see RemoteRelationValidator} over every server at cache warm-up, so a
 * writable relation to a remote type, a foreign key its owner can't filter by, or
 * `admitsLinkage()` on a relation to no remote type fails the build rather than a
 * request. It also refuses a to-many read through a foreign key into a remote type that
 * has no paginator: its owner answers a page at a time, so reading it whole would
 * silently stop at the owner's default page size. Not optional.
 */
final class RemoteRelationWarmer implements CacheWarmerInterface
{
    /**
     * @param list<string> $serverNames
     */
    public function __construct(
        private readonly ServerProvider $servers,
        private readonly array $serverNames,
    ) {}

    public function isOptional(): bool
    {
        return false;
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        foreach ($this->serverNames as $name) {
            $server = $this->servers->get($name);
            RemoteRelationValidator::validateServer($server);
            $this->guardPages($server, $name);
        }

        return [];
    }

    /**
     * @throws \LogicException
     */
    private function guardPages(Server $server, string $name): void
    {
        foreach ($server->resources()->types() as $type) {
            if (!$server->hasResourceFor($type)) {
                continue;
            }

            foreach ($server->resourceFor($type)->allFields() as $field) {
                if (!$field instanceof RelationInterface || !$field->isToMany() || ForeignKey::nameOf($field) === null) {
                    continue;
                }
                $relatedType = $field->relatedTypes()[0] ?? null;
                if ($relatedType === null || !$server->hasSerializerFor($relatedType) || !$server->serializerFor($relatedType) instanceof RemoteSerializer) {
                    continue;
                }

                if ($server->linkagePaginator($field) === null) {
                    throw new \LogicException(\sprintf(
                        'Relation "%s" on type "%s" (server "%s") reads the remote type "%s" through a foreign key without a paginator. Its owner answers a page at a time, so give the relation or the server a paginator rather than read every member.',
                        $field->name(),
                        $type,
                        $name,
                        $relatedType,
                    ));
                }
            }
        }
    }
}
