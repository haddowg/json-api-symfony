<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Exception\RemoteContractMismatch;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\WindowInterface;
use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApi\Remote\IncludePushDown;
use haddowg\JsonApi\Remote\PushDown;
use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteResourceObject;
use haddowg\JsonApi\Remote\RemoteTransportInterface;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\AdmitsLinkageInterface;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\Federation\FederationContextHolder;
use haddowg\JsonApiBundle\Federation\RemoteTypeRegistry;
use haddowg\JsonApiBundle\Server\ServerProvider;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The data provider of every remote type: it reads a type another server owns from that
 * owner, through a {@see RemoteTransportInterface}, with the caller's forwarded headers.
 *
 * - {@see fetchByIds()} reads `GET /{type}?filter[id]=…`, and {@see admitIds()} the same
 *   with an empty fieldset, an id-only read.
 * - {@see fetchByForeignKey()} reads a relation declared with a foreign key as a
 *   partitioned page, `GET /{type}?filter[{fk}]=…&page[partition]={fk}&page[size]=n`, when
 *   the owner partitions by that key, and one read per parent otherwise.
 * - {@see fetchRelatedCollectionBatch()} answers a relation whose parent holds the remote
 *   ids, by id. A relation the request doesn't include renders its stored ids without a
 *   read, unless it declares `admitsLinkage()`, which checks them with {@see admitIds()}.
 * - {@see fetchOne()} reads `GET /{type}/{id}`. {@see fetchCollection()} is refused: a
 *   remote type has no endpoints on this server.
 *
 * An included read sends the owner the part of the include path below the hop that the
 * owner can finish itself, with the fieldsets for it. Ids are sent in chunks so no read's
 * path and query exceed `$maxUrlLength` characters. Every resource an owner's answer held
 * is kept for the rest of the request and answers a later lookup by id, until
 * {@see reset()}.
 *
 * One provider registry serves every server, so it claims a type only when the request's
 * server registers that type as remote. Outside a request it claims a type that is remote
 * somewhere and that no server owns.
 *
 * @extends AbstractDataProvider<RemoteResourceObject>
 */
final class RemoteDataProvider extends AbstractDataProvider implements FetchesByIdsInterface, AdmitsIdsInterface, ReadsByForeignKeyInterface, ResetInterface
{
    public const int DEFAULT_MAX_URL_LENGTH = 6144;

    public const int DEFAULT_MAX_PARTITIONS = 50;

    /**
     * Every resource of a remote type an owner answered with this request, by type and id.
     *
     * @var array<string, array<string, RemoteResourceObject>>
     */
    private array $known = [];

    /**
     * The ids an id-only read admitted this request, by type.
     *
     * @var array<string, array<string, true>>
     */
    private array $admitted = [];

    /** @var array<string, bool> */
    private array $servedLocally = [];

    /**
     * @param \Closure(): ServerProvider $servers
     * @param list<string>               $serverNames every configured server
     */
    public function __construct(
        private readonly RemoteTypeRegistry $types,
        private readonly RemoteTransportInterface $transport,
        private readonly FederationContextHolder $context,
        private readonly \Closure $servers,
        private readonly array $serverNames = [ServerProvider::DEFAULT_SERVER],
        private readonly ?LoggerInterface $logger = null,
        private readonly int $maxUrlLength = self::DEFAULT_MAX_URL_LENGTH,
        private readonly int $maxPartitions = self::DEFAULT_MAX_PARTITIONS,
    ) {}

    public function reset(): void
    {
        $this->known = [];
        $this->admitted = [];
    }

    public function supports(string $type): bool
    {
        $server = $this->types->currentServer();
        if ($server !== null) {
            return $this->types->descriptor($server, $type) !== null;
        }

        return $this->types->isRemoteAnywhere($type) && !$this->isServedLocally($type);
    }

    public function scopesRelatedReads(RelationInterface $relation): bool
    {
        return true;
    }

    public function scopesFetchByIds(string $type): bool
    {
        return true;
    }

    public function fetchOne(string $type, string $id): ?RemoteResourceObject
    {
        $known = $this->known[$type][$id] ?? null;
        if ($known !== null) {
            return $known;
        }

        $descriptor = $this->descriptor($type, null);
        [$document] = $this->transport->send([RemoteRequest::one($descriptor, $id, null, $this->context->current())]);
        if ($document->status === 404) {
            return null;
        }

        return $this->answered([$document])[0][0] ?? null;
    }

    /**
     * @return CollectionResult<RemoteResourceObject>
     */
    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        throw new \LogicException(\sprintf('The remote type "%s" has no collection endpoint on this server; its owner serves it.', $type));
    }

    /**
     * @return list<RemoteResourceObject>
     */
    public function fetchByIds(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        return \array_values($this->readByIds($this->descriptor($type, $request), $ids, null, FederationContext::fromRequest($request), null));
    }

    public function admitIds(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        $descriptor = $this->descriptor($type, $request);
        $admitted = [];
        $unknown = [];
        foreach (\array_unique($ids) as $id) {
            if (isset($this->known[$type][$id]) || isset($this->admitted[$type][$id])) {
                $admitted[] = $id;
            } else {
                $unknown[] = $id;
            }
        }

        if ($unknown !== [] && $descriptor->idFilter !== null) {
            $idOnly = new PushDown(fields: [$type => '']);
            $requests = $this->chunked($unknown, fn(string ...$chunk): RemoteRequest => RemoteRequest::collection($descriptor, [$descriptor->idFilter => \array_values($chunk)], $idOnly, FederationContext::fromRequest($request)));
            foreach ($this->answered($this->transport->send($requests), false) as $resources) {
                foreach ($resources as $resource) {
                    $this->admitted[$type][$resource->id()] = true;
                    $admitted[] = $resource->id();
                }
            }
        } elseif ($unknown !== []) {
            foreach ($this->readByIds($descriptor, $unknown, null, FederationContext::fromRequest($request), null) as $resource) {
                $admitted[] = $resource->id();
            }
        }

        return \array_values(\array_unique($admitted));
    }

    public function fetchRelatedCollectionBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $relatedTypes = $relation->relatedTypes();
        if (\count($relatedTypes) !== 1) {
            return RelatedBatch::unsupported();
        }

        $type = $relatedTypes[0];
        $descriptor = $this->descriptor($type, $request);
        $server = $this->server($request);
        $serializer = $server->serializerFor($parentType);

        $stored = [];
        $all = [];
        foreach ($parents as $parent) {
            $ids = self::storedIds($relation->readValue($parent, $request), $type);
            $stored[$serializer->getId($parent)] = $ids;
            \array_push($all, ...$ids);
        }
        $all = \array_values(\array_unique($all));

        $hop = $this->hop($server, $request, $parentType, $relation, $parents[0] ?? null);
        if ($hop['loads']) {
            $rows = $this->readByIds($descriptor, $all, $this->pushDown($server, $descriptor, $hop['paths'], $request), FederationContext::fromRequest($request), $hop['includePath']);
        } else {
            // Linkage alone renders the stored ids, unless the relation asks the owner first.
            $kept = $relation instanceof AdmitsLinkageInterface && $relation->admitsLinkage() && $all !== []
                ? \array_flip($this->admitIds($type, $all, $request))
                : \array_flip($all);
            $rows = [];
            foreach ($all as $id) {
                if (isset($kept[$id])) {
                    $rows[$id] = $this->known[$type][$id] ?? RemoteResourceObject::identifier($type, $id);
                }
            }
        }

        $results = [];
        foreach ($stored as $wireId => $ids) {
            $items = [];
            foreach ($ids as $id) {
                if (isset($rows[$id])) {
                    $items[] = $rows[$id];
                }
            }
            $results[$wireId] = $relation->isToMany() ? self::window($items, $criteria->window) : new CollectionResult(\array_slice($items, 0, 1));
        }

        return new RelatedBatch($results);
    }

    public function fetchByForeignKey(
        string $relatedType,
        RelationInterface $relation,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $descriptor = $this->descriptor($relatedType, $request);
        $server = $this->server($request);
        $hop = $this->hop($server, $request, $parents->type, $relation, \array_values($parents->parents)[0] ?? null);
        $pushDown = $this->pushDown($server, $descriptor, $hop['paths'], $request);

        $pages = $this->partitions($descriptor, $foreignKey, $parents, $criteria->window, $criteria->wantsCount, $pushDown, FederationContext::fromRequest($request), $hop['includePath']);

        $results = [];
        foreach ($parents->keys as $wireId => $key) {
            $page = $pages[self::keyString($key)] ?? ['items' => [], 'meta' => []];
            $results[(string) $wireId] = self::pageResult($page['items'], $page['meta'], $criteria->window);
        }

        return new RelatedBatch($results);
    }

    public function countByForeignKey(
        string $relatedType,
        RelationInterface $relation,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        $descriptor = $this->descriptor($relatedType, $request);
        $pages = $this->partitions($descriptor, $foreignKey, $parents, new OffsetWindow(0, 1), true, new PushDown(fields: [$relatedType => '']), FederationContext::fromRequest($request), null);

        $counts = [];
        foreach ($parents->keys as $wireId => $key) {
            $page = $pages[self::keyString($key)] ?? ['items' => [], 'meta' => []];
            $total = $page['meta']['total'] ?? null;
            $counts[(string) $wireId] = \is_int($total) ? $total : \count($page['items']);
        }

        return $counts;
    }

    /**
     * Each parent key's first page of the rows whose foreign key holds it: one partitioned
     * read per chunk of keys when the owner partitions by the key, else one read per key.
     *
     * @return array<string, array{items: list<RemoteResourceObject>, meta: array<string, mixed>}> keyed by the parent key
     */
    private function partitions(
        RemoteTypeDescriptor $descriptor,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        ?WindowInterface $window,
        bool $count,
        PushDown $pushDown,
        FederationContext $context,
        ?string $includePath,
    ): array {
        $filter = $foreignKey->column;
        $values = [];
        foreach ($parents->keys as $key) {
            $value = self::keyString($key);
            if ($value !== null) {
                $values[$value] = $value;
            }
        }
        if ($values === []) {
            return [];
        }

        $page = $this->pageQuery($descriptor, $window);
        $partitioned = \in_array($filter, $descriptor->partitions, true);
        $build = static fn(string ...$chunk): RemoteRequest => self::filterRead($descriptor, $filter, \array_values($chunk), $pushDown, $context, $partitioned ? ['partition' => $filter, ...$page] : $page, $count, $includePath);

        $requests = $partitioned
            ? $this->chunked(\array_values($values), $build, $this->maxPartitions)
            : \array_map(static fn(string $value): RemoteRequest => $build($value), \array_values($values));
        $documents = $this->transport->send($requests);
        $answered = $this->answered($documents);

        $pages = [];
        foreach ($documents as $index => $document) {
            $resources = [];
            foreach ($answered[$index] as $resource) {
                $resources[$resource->id()] = $resource;
            }

            if (!$partitioned) {
                $value = \array_values($values)[$index];
                $pages[$value] = ['items' => \array_values($resources), 'meta' => self::map(self::map(self::map($document->body)['meta'] ?? null)['page'] ?? null)];

                continue;
            }

            foreach (self::map(self::map(self::map($document->body)['meta'] ?? null)['partitions'] ?? null) as $value => $partition) {
                $partition = self::map($partition);
                $items = [];
                foreach (\is_array($partition['ids'] ?? null) ? $partition['ids'] : [] as $id) {
                    if ((\is_string($id) || \is_int($id)) && isset($resources[(string) $id])) {
                        $items[] = $resources[(string) $id];
                    }
                }
                $pages[(string) $value] = ['items' => $items, 'meta' => self::map($partition['page'] ?? null)];
            }
        }

        return $pages;
    }

    /**
     * A read of the rows whose `$filter` holds one of `$values`, asking for the owner's
     * count when `$count` is set.
     *
     * @param list<string>          $values
     * @param array<string, string> $page
     */
    private static function filterRead(RemoteTypeDescriptor $descriptor, string $filter, array $values, PushDown $pushDown, FederationContext $context, array $page, bool $count, ?string $includePath): RemoteRequest
    {
        $request = RemoteRequest::collection($descriptor, [$filter => $values], $pushDown, $context, $page, $includePath);

        return $count ? new RemoteRequest($request->owner, $request->path, [...$request->query, 'withCount' => '_self_'], $request->headers, $request->includePath) : $request;
    }

    /**
     * The `page[...]` members that ask the owner, in its own paginator's keys, for the
     * window the caller cuts. A window the owner's strategy can't express falls back to
     * its first page of the window's size.
     *
     * @return array<string, string>
     */
    private function pageQuery(RemoteTypeDescriptor $descriptor, ?WindowInterface $window): array
    {
        if ($window === null) {
            return [];
        }

        [$offset, $limit] = match (true) {
            $window instanceof OffsetWindow => [$window->offset, $window->limit],
            $window instanceof CursorWindow => [0, $window->limit],
            default => [0, 0],
        };
        if ($limit <= 0) {
            return [];
        }

        $stamp = $descriptor->paginator ?? [];
        $strategy = $stamp['strategy'] ?? 'page';
        $keys = self::map($stamp['keys'] ?? null);
        $key = static fn(string $member, string $default): string => \is_string($keys[$member] ?? null) ? $keys[$member] : $default;

        return match ($strategy) {
            'offset' => [$key('offset', 'offset') => (string) $offset, $key('limit', 'limit') => (string) $limit],
            'cursor' => [$key('size', 'size') => (string) $limit],
            'fixed' => [$key('number', 'number') => (string) (\intdiv($offset, $limit) + 1)],
            default => $offset % $limit === 0
                ? [$key('number', 'number') => (string) (\intdiv($offset, $limit) + 1), $key('size', 'size') => (string) $limit]
                : [$key('size', 'size') => (string) $limit],
        };
    }

    /**
     * The rows of `$descriptor`'s type with the ids `$ids`, keyed by id: those this request
     * already read, then the rest by id, in chunks.
     *
     * @param list<string> $ids
     *
     * @return array<string, RemoteResourceObject>
     */
    private function readByIds(RemoteTypeDescriptor $descriptor, array $ids, ?PushDown $pushDown, FederationContext $context, ?string $includePath): array
    {
        $type = $descriptor->type;
        $found = [];
        $missing = [];
        foreach (\array_unique($ids) as $id) {
            if (isset($this->known[$type][$id])) {
                $found[$id] = $this->known[$type][$id];
            } else {
                $missing[] = $id;
            }
        }
        if ($missing === []) {
            return $found;
        }

        $requests = $descriptor->idFilter !== null
            ? $this->chunked($missing, static fn(string ...$chunk): RemoteRequest => RemoteRequest::collection($descriptor, [(string) $descriptor->idFilter => \array_values($chunk)], $pushDown, $context, includePath: $includePath))
            : \array_map(static fn(string $id): RemoteRequest => RemoteRequest::one($descriptor, $id, $pushDown, $context, $includePath), $missing);

        $documents = $this->transport->send($requests);
        foreach ($documents as $index => $document) {
            // A read of one resource the owner doesn't have, or won't show the caller.
            if ($descriptor->idFilter === null && $document->status === 404) {
                unset($documents[$index]);
            }
        }

        foreach ($this->answered(\array_values($documents)) as $resources) {
            foreach ($resources as $resource) {
                if (\in_array($resource->id(), $missing, true)) {
                    $found[$resource->id()] = $resource;
                }
            }
        }

        return $found;
    }

    /**
     * Each document's primary resources, once every document answered with success, and
     * the resources of remote types each carried remembered for the request. An owner's
     * refusal of a read built from its own descriptor is logged as the contract bug it is.
     *
     * @param list<RemoteDocument> $documents
     *
     * @return list<list<RemoteResourceObject>>
     */
    private function answered(array $documents, bool $remember = true): array
    {
        $answered = [];
        foreach ($documents as $document) {
            try {
                $document->orFail();
            } catch (RemoteContractMismatch $exception) {
                $this->logger?->error('The owner "{owner}" refused a read built from its remote type descriptor with status {status}. Check the descriptor with remote:verify.', [
                    'owner' => $exception->owner,
                    'status' => $exception->ownerStatus,
                    'uri' => $document->request->uri(),
                    'errors' => $exception->ownerErrors,
                    'exception' => $exception,
                ]);

                throw $exception;
            }

            $answered[] = $document->resources();
            if ($remember) {
                $this->remember($document);
            }
        }

        return $answered;
    }

    private function remember(RemoteDocument $document): void
    {
        $server = $this->types->currentServer() ?? ServerProvider::DEFAULT_SERVER;
        $index = $document->index();
        foreach ($index->all() as $raw) {
            $type = $raw['type'] ?? null;
            if (!\is_string($type) || $this->types->descriptor($server, $type) === null) {
                continue;
            }
            $resource = new RemoteResourceObject($raw, $index);
            $this->known[$type][$resource->id()] ??= $resource;
        }
    }

    /**
     * `$values` split into reads whose path and query stay within the URL limit, and that
     * hold at most `$max` values each.
     *
     * @param list<string>                         $values
     * @param \Closure(string...): RemoteRequest $build
     *
     * @return list<RemoteRequest>
     */
    private function chunked(array $values, \Closure $build, ?int $max = null): array
    {
        $requests = [];
        $chunk = [];
        $length = 0;
        foreach ($values as $value) {
            // A value adds itself, encoded, and an encoded comma.
            $cost = \strlen(\rawurlencode($value)) + 3;
            if ($chunk !== [] && ($length + $cost > $this->maxUrlLength || ($max !== null && \count($chunk) >= $max))) {
                $requests[] = $build(...$chunk);
                $chunk = [];
            }
            if ($chunk === []) {
                $length = \strlen($build($value)->uri());
                $chunk[] = $value;

                continue;
            }
            $chunk[] = $value;
            $length += $cost;
        }
        if ($chunk !== []) {
            $requests[] = $build(...$chunk);
        }

        return $requests;
    }

    /**
     * Where `$relation` of `$parentType` sits in the request: whether the request reads
     * its targets (an include through it, or its related endpoint), the first include
     * path ending at it, and the include paths that continue past it.
     *
     * @return array{loads: bool, includePath: ?string, paths: list<string>}
     */
    private function hop(Server $server, JsonApiRequestInterface $request, string $parentType, RelationInterface $relation, ?object $parent): array
    {
        $type = $request->getAttribute('_jsonapi_type');
        $endpoint = $request->getAttribute('relationship');
        if (\is_string($endpoint) && $type === $parentType && $endpoint === $relation->name()) {
            return $request->getAttribute('_jsonapi_relationship_endpoint') === true
                ? ['loads' => false, 'includePath' => null, 'paths' => []]
                : ['loads' => true, 'includePath' => null, 'paths' => $request->getIncludePaths()];
        }

        $root = \is_string($type) ? $type : null;
        if ($root !== null && \is_string($endpoint)) {
            $root = $this->relatedTypeOf($server, $root, $endpoint);
        }

        $loads = false;
        $includePath = null;
        $paths = [];
        foreach ($request->getIncludePaths() as $path) {
            $segments = \explode('.', $path);
            $current = $root;
            foreach ($segments as $position => $segment) {
                if ($current === null) {
                    break;
                }
                if ($current === $parentType && $segment === $relation->name()) {
                    $loads = true;
                    $includePath ??= \implode('.', \array_slice($segments, 0, $position + 1));
                    $rest = \implode('.', \array_slice($segments, $position + 1));
                    if ($rest !== '' && !\in_array($rest, $paths, true)) {
                        $paths[] = $rest;
                    }

                    break;
                }
                $current = $this->relatedTypeOf($server, $current, $segment);
            }
        }

        // A relation its resource includes by default loads too.
        if (!$loads && $parent !== null && $root === $parentType) {
            $resource = $server->hasResourceFor($parentType) ? $server->resourceFor($parentType) : null;
            $loads = $resource instanceof AbstractResource && \in_array($relation->name(), $resource->getDefaultIncludedRelationships($parent), true);
        }

        return ['loads' => $loads, 'includePath' => $includePath, 'paths' => $paths];
    }

    /**
     * The one type `$relation` of `$type` relates to, read from its resource or its
     * descriptor, or `null` when there is none or several.
     */
    private function relatedTypeOf(Server $server, string $type, string $relation): ?string
    {
        if ($server->hasResourceFor($type)) {
            $related = $server->resourceFor($type)->relationNamed($relation)?->relatedTypes() ?? [];
        } else {
            $related = $server->resources()->remoteType($type)?->relation($relation)->relatedTypes ?? [];
        }

        return \count($related) === 1 ? $related[0] : null;
    }

    /**
     * @param list<string> $paths the include paths below the hop
     */
    private function pushDown(Server $server, RemoteTypeDescriptor $descriptor, array $paths, JsonApiRequestInterface $request): PushDown
    {
        return IncludePushDown::forServer($server)->split($descriptor, $paths, $request);
    }

    private function descriptor(string $type, ?JsonApiRequestInterface $request): RemoteTypeDescriptor
    {
        $server = $this->serverName($request);
        $descriptor = $server !== null ? $this->types->descriptor($server, $type) : null;
        if ($descriptor !== null) {
            return $descriptor;
        }

        foreach ($this->types->servers() as $name) {
            $descriptor = $this->types->descriptor($name, $type);
            if ($descriptor !== null) {
                return $descriptor;
            }
        }

        throw new \LogicException(\sprintf('"%s" is not a remote type of any server.', $type));
    }

    private function server(JsonApiRequestInterface $request): Server
    {
        return ($this->servers)()->get($this->serverName($request));
    }

    private function serverName(?JsonApiRequestInterface $request): ?string
    {
        $name = $request?->getAttribute('_jsonapi_server');

        return \is_string($name) && $name !== '' ? $name : $this->types->currentServer();
    }

    private function isServedLocally(string $type): bool
    {
        if (!isset($this->servedLocally[$type])) {
            $servers = ($this->servers)();
            $local = false;
            foreach ($this->serverNames as $name) {
                if (\in_array($type, $servers->get($name)->resources()->types(), true)) {
                    $local = true;

                    break;
                }
            }
            $this->servedLocally[$type] = $local;
        }

        return $this->servedLocally[$type];
    }

    /**
     * The ids of `$type` a parent's value holds: a remote resource, an id, or a list of
     * either.
     *
     * @return list<string>
     */
    private static function storedIds(mixed $value, string $type): array
    {
        if ($value === null) {
            return [];
        }
        if ($value instanceof RemoteResourceObject) {
            return $value->type() === $type ? [$value->id()] : [];
        }
        if (\is_iterable($value)) {
            $ids = [];
            foreach ($value as $member) {
                \array_push($ids, ...self::storedIds($member, $type));
            }

            return $ids;
        }

        $id = self::keyString($value);

        return $id === null ? [] : [$id];
    }

    private static function keyString(mixed $key): ?string
    {
        return \is_string($key) || \is_int($key) || $key instanceof \Stringable ? (string) $key : null;
    }

    /**
     * A page cut in memory from every member a parent holds.
     *
     * @param list<RemoteResourceObject> $items
     *
     * @return CollectionResult<RemoteResourceObject>
     */
    private static function window(array $items, ?WindowInterface $window): CollectionResult
    {
        [$offset, $limit] = match (true) {
            $window instanceof OffsetWindow => [$window->offset, $window->limit],
            $window instanceof CursorWindow => [0, $window->limit],
            default => [0, null],
        };
        if ($limit === null) {
            return new CollectionResult($items);
        }

        return new CollectionResult(\array_slice($items, $offset, $limit), \count($items), true, $offset + $limit < \count($items));
    }

    /**
     * A partition's page as the caller's result: its members and the owner's count, or
     * whether more follow.
     *
     * @param list<RemoteResourceObject> $items
     * @param array<string, mixed>       $meta  the owner's page meta for the partition
     *
     * @return CollectionResult<RemoteResourceObject>
     */
    private static function pageResult(array $items, array $meta, ?WindowInterface $window): CollectionResult
    {
        if ($window === null) {
            return new CollectionResult($items);
        }

        $total = \is_int($meta['total'] ?? null) ? $meta['total'] : null;
        $hasMore = match (true) {
            \is_bool($meta['hasMore'] ?? null) => $meta['hasMore'],
            \is_int($meta['currentPage'] ?? null) && \is_int($meta['lastPage'] ?? null) => $meta['currentPage'] < $meta['lastPage'],
            $total !== null && $window instanceof OffsetWindow => $window->offset + \count($items) < $total,
            default => false,
        };

        return new CollectionResult($items, $total, true, $hasMore);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
