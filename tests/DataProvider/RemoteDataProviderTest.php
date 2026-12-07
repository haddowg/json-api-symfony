<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider;

use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Exception\AuthenticationRequired;
use haddowg\JsonApi\Exception\FilterParamUnrecognized;
use haddowg\JsonApi\Exception\RemoteContractMismatch;
use haddowg\JsonApi\Exception\RemoteUnavailable;
use haddowg\JsonApi\Exception\SortParamUnrecognized;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorBoundary;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteResourceObject;
use haddowg\JsonApi\Remote\RemoteTransportInterface;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\DataProvider\ForeignKeyParents;
use haddowg\JsonApiBundle\DataProvider\RemoteDataProvider;
use haddowg\JsonApiBundle\Federation\FederationContextHolder;
use haddowg\JsonApiBundle\Federation\RemoteRelationWarmer;
use haddowg\JsonApiBundle\Federation\RemoteTypeRegistry;
use haddowg\JsonApiBundle\Server\ResourceLocator;
use haddowg\JsonApiBundle\Server\ServerFactory;
use haddowg\JsonApiBundle\Server\ServerProvider;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The remote provider against a recording transport: `leads` is local on the `default`
 * server and relates to `campaigns`, which the owner `crm` serves and partitions by
 * `lead`.
 */
#[CoversClass(RemoteDataProvider::class)]
final class RemoteDataProviderTest extends TestCase
{
    private string $directory = '';

    private RecordingTransport $transport;

    private RequestStack $requests;

    private RemoteTypeRegistry $types;

    private ServerProvider $servers;

    /** @var list<array{level: string, message: string}> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/remote-data-provider-' . \bin2hex(\random_bytes(4));
        \mkdir($this->directory);
        \file_put_contents($this->directory . '/campaigns.json', self::campaigns()->toJson());
        \file_put_contents($this->directory . '/organisations.json', (new RemoteTypeDescriptor('organisations', 'crm', idFilter: 'id', listFilters: ['id']))->toJson());

        $this->transport = new RecordingTransport();
        $this->requests = new RequestStack();
        $this->types = new RemoteTypeRegistry(['default' => [$this->directory . '/campaigns.json', $this->directory . '/organisations.json']], $this->requests);
        $this->servers = $this->servers();
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->directory . '/*') ?: [] as $file) {
            \unlink($file);
        }
        \rmdir($this->directory);
    }

    #[Test]
    public function itClaimsTheRemoteTypesOfTheRequestsServerOnly(): void
    {
        $provider = $this->provider();

        self::assertTrue($provider->supports('campaigns'), 'outside a request, a type no server owns');
        self::assertFalse($provider->supports('leads'));

        $admin = Request::create('/admin/things');
        $admin->attributes->set('_jsonapi_server', 'admin');
        $this->requests->push($admin);
        self::assertFalse($provider->supports('campaigns'), 'admin registers no remote types');

        $scoped = $this->provider();
        $claimed = $this->types->on('default', static fn(): bool => $scoped->supports('campaigns'));
        self::assertTrue($claimed);
    }

    #[Test]
    public function aForeignKeyReadIsOnePartitionedReadKeyingEveryParent(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => [
            'data' => [self::campaign('c1'), self::campaign('c2')],
            'meta' => ['partitions' => [
                '1' => ['ids' => ['c1', 'c2'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'total' => 3, 'lastPage' => 2]],
                '2' => ['ids' => ['c2'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'total' => 1, 'lastPage' => 1]],
                '3' => ['ids' => [], 'page' => ['currentPage' => 1, 'perPage' => 2, 'total' => 0, 'lastPage' => 0]],
            ]],
        ];

        $batch = $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1', '2', '3', '4']), $this->criteria(new OffsetWindow(0, 2)), $this->request(['include' => 'campaigns']));

        self::assertCount(1, $this->transport->sent);
        self::assertSame('/campaigns?filter%5Blead%5D=1%2C2%2C3%2C4&page%5Bpartition%5D=lead&page%5Bnumber%5D=1&page%5Bsize%5D=2', $this->transport->sent[0]->uri());
        self::assertSame(['Authorization' => 'Bearer caller'], $this->transport->sent[0]->headers);
        self::assertSame('campaigns', $this->transport->sent[0]->includePath);

        self::assertSame(['c1', 'c2'], self::ids($batch->for('1')->items));
        self::assertSame(3, $batch->for('1')->total);
        self::assertTrue($batch->for('1')->hasMore);
        self::assertFalse($batch->for('2')->hasMore);
        self::assertTrue($batch->has('3'));
        self::assertTrue($batch->has('4'), 'a parent the owner answered nothing for is keyed too');
        self::assertSame([], self::ids($batch->for('4')->items));
    }

    #[Test]
    public function aForeignKeyReadWithoutAWindowIsRefusedRatherThanTruncated(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('would stop at its owner\'s default page size');

        try {
            $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $this->criteria(), $this->request());
        } finally {
            self::assertSame([], $this->transport->sent);
        }
    }

    #[Test]
    public function aToManyIntoARemoteTypeWithoutAPaginatorFailsTheBuild(): void
    {
        (new RemoteRelationWarmer($this->servers, ['default', 'admin']))->warmUp('');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Relation "campaigns" on type "leads" (server "default") reads the remote type "campaigns" through a foreign key without a paginator');
        (new RemoteRelationWarmer($this->servers(maxPerPage: 0), ['default']))->warmUp('');
    }

    #[Test]
    public function aCursorPagedToManyIntoATypeItsOwnerCannotPageByCursorFailsTheBuild(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('pages the remote type "campaigns" by cursor, which its owner doesn\'t offer');
        (new RemoteRelationWarmer($this->servers(lead: CursorLeadResource::class), ['default']))->warmUp('');
    }

    #[Test]
    public function idsAreSplitSoNoReadExceedsTheUrlLimit(): void
    {
        $ids = \array_map(static fn(int $id): string => 'campaign-' . $id, \range(1, 60));
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => []];

        $this->provider(maxUrlLength: 256)->fetchByIds('campaigns', $ids, $this->request());

        self::assertGreaterThan(1, \count($this->transport->sent));
        $sent = [];
        foreach ($this->transport->sent as $request) {
            self::assertLessThanOrEqual(256, \strlen($request->uri()));
            \array_push($sent, ...\explode(',', $request->query['filter[id]'] ?? ''));
        }
        self::assertSame($ids, $sent);
    }

    #[Test]
    public function theUrlLimitCountsTheOwnersBaseUri(): void
    {
        $ids = \array_map(static fn(int $id): string => 'campaign-' . $id, \range(1, 30));
        $base = 'https://crm.internal/' . \str_repeat('x', 120);
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => []];

        $this->provider(maxUrlLength: 256, baseUris: ['crm' => $base])->fetchByIds('campaigns', $ids, $this->request());

        self::assertGreaterThan(2, \count($this->transport->sent));
        foreach ($this->transport->sent as $request) {
            self::assertLessThanOrEqual(256, \strlen($base) + \strlen($request->uri()));
        }
    }

    #[Test]
    public function aReadGoesToTheOwnersOwnPathsInTheKeysOfTheStrategyThatPartitions(): void
    {
        \file_put_contents($this->directory . '/campaigns.json', (new RemoteTypeDescriptor(
            type: 'campaigns',
            owner: 'crm',
            idFilter: 'id',
            listFilters: ['id', 'lead'],
            partitions: ['lead'],
            paginator: ['strategy' => 'multi', 'default' => 'offset'],
            collectionPath: '/marketing/campaigns',
            resourcePath: '/marketing/campaigns/{id}',
            paginatorArms: [
                'offset' => ['strategy' => 'offset', 'keys' => ['offset' => 'offset', 'limit' => 'limit']],
                'page' => ['strategy' => 'page', 'keys' => ['number' => 'n', 'size' => 's'], 'partitions' => ['lead']],
                'cursor' => ['strategy' => 'cursor', 'keys' => ['size' => 'size', 'after' => 'after', 'before' => 'before'], 'partitions' => ['lead']],
            ],
        ))->toJson());
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [], 'meta' => ['partitions' => []]];
        $provider = $this->provider();

        $provider->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $this->criteria(new OffsetWindow(10, 5)), $this->request());
        $provider->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), window: new CursorWindow(3)), $this->request());
        $provider->fetchOne('campaigns', 'c1');

        // The offset default doesn't partition by lead, so the page arm is selected by kind.
        self::assertSame('/marketing/campaigns?filter%5Blead%5D=1&page%5Bpartition%5D=lead&page%5Bn%5D=3&page%5Bs%5D=5&page%5Bkind%5D=page', $this->transport->sent[0]->uri());
        // A cursor page is the plain filtered read, whose links carry the owner's cursors.
        self::assertSame('/marketing/campaigns?filter%5Blead%5D=1&page%5Bsize%5D=3&page%5Bkind%5D=cursor', $this->transport->sent[1]->uri());
        self::assertSame('/marketing/campaigns/c1', $this->transport->sent[2]->uri());
    }

    #[Test]
    public function aLaterCursorPagePassesTheOwnersCursorOnAndLinksWithItsNext(): void
    {
        \file_put_contents($this->directory . '/campaigns.json', (new RemoteTypeDescriptor(
            type: 'campaigns',
            owner: 'crm',
            idFilter: 'id',
            listFilters: ['id', 'lead'],
            partitions: ['lead'],
            paginator: ['strategy' => 'cursor', 'keys' => ['after' => 'after', 'before' => 'before', 'size' => 'size'], 'partitions' => ['lead']],
        ))->toJson());
        $this->transport->answer = static fn(RemoteRequest $request): array => [
            'data' => [self::campaign('c3'), self::campaign('c4')],
            'links' => [
                'next' => ['href' => 'https://crm.internal/campaigns?filter%5Blead%5D=1&page%5Bafter%5D=OWNER-NEXT&page%5Bsize%5D=2'],
                'prev' => 'https://crm.internal/campaigns?filter%5Blead%5D=1&page%5Bbefore%5D=OWNER-PREV&page%5Bsize%5D=2',
            ],
        ];
        $request = new JsonApiRequest((new ServerRequest('GET', '/leads/1/campaigns'))
            ->withQueryParams(['page' => ['after' => 'OWNER-CURSOR', 'size' => '2']])
            ->withAttribute('_jsonapi_server', 'default')
            ->withAttribute('_jsonapi_type', 'leads')
            ->withAttribute('relationship', 'campaigns'));
        $window = new CursorWindow(2, new CursorBoundary(['id' => 'c2'], true));
        $criteria = new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), window: $window);

        $page = $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $criteria, $request)->for('1');

        self::assertSame('/campaigns?filter%5Blead%5D=1&page%5Bsize%5D=2&page%5Bafter%5D=OWNER-CURSOR', $this->transport->sent[0]->uri());
        self::assertInstanceOf(CursorCollectionResult::class, $page);
        self::assertSame(['c3', 'c4'], self::ids($page->items));
        self::assertSame('OWNER-NEXT', $page->cursorAfter);
        self::assertSame('OWNER-PREV', $page->cursorBefore);
        self::assertTrue($page->hasMore);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('can\'t be read for 2 parents at once');
        $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1', '2']), $criteria, $request);
    }

    #[Test]
    public function aCursorPageOfAnOwnerWithoutCursorsIsRefused(): void
    {
        $criteria = new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), window: new CursorWindow(2));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('offers no cursor pages');
        $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $criteria, $this->request());
    }

    #[Test]
    public function theRelatedEndpointForwardsTheFilterAndSortTheDescriptorListsAndRefusesTheRest(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [], 'meta' => ['partitions' => []]];
        $related = fn(array $query): JsonApiRequestInterface => new JsonApiRequest((new ServerRequest('GET', '/leads/1/campaigns'))
            ->withQueryParams($query)
            ->withAttribute('_jsonapi_server', 'default')
            ->withAttribute('_jsonapi_type', 'leads')
            ->withAttribute('relationship', 'campaigns'));
        $read = fn(array $query): mixed => $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $this->criteria(new OffsetWindow(0, 5)), $related($query));

        $read(['filter' => ['status' => ['live', 'draft']], 'sort' => '-name']);
        self::assertSame('live,draft', $this->transport->sent[0]->query['filter[status]'] ?? null);
        self::assertSame('-name', $this->transport->sent[0]->query['sort'] ?? null);

        foreach ([
            [['filter' => ['bogus' => '1']], FilterParamUnrecognized::class],
            [['filter' => ['lead' => '2']], FilterParamUnrecognized::class],
            [['sort' => 'bogus'], SortParamUnrecognized::class],
        ] as [$query, $refusal]) {
            try {
                $read($query);
                self::fail('Refused: ' . \json_encode($query));
            } catch (\Exception $exception) {
                self::assertInstanceOf($refusal, $exception);
            }
        }
        self::assertCount(1, $this->transport->sent);
    }

    #[Test]
    public function aResourceAnyAnswerHeldIsReadOnceARequest(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => [
            'data' => [self::campaign('c1')],
            'included' => [['type' => 'organisations', 'id' => 'o1', 'attributes' => ['name' => 'Acme']]],
        ];
        $provider = $this->provider();

        $provider->fetchByIds('campaigns', ['c1'], $this->request());
        $again = $provider->fetchByIds('campaigns', ['c1'], $this->request());
        $organisation = $provider->fetchByIds('organisations', ['o1'], $this->request());

        self::assertCount(1, $this->transport->sent);
        self::assertSame(['c1'], self::ids($again));
        self::assertSame(['name' => 'Acme'], $organisation[0]->attributes());

        $provider->reset();
        $provider->fetchByIds('campaigns', ['c1'], $this->request());
        self::assertCount(2, $this->transport->sent);
    }

    #[Test]
    public function aResourceReadWithANarrowerFieldsetIsReadAgain(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [self::campaign('c1')]];
        $provider = $this->provider();
        $narrow = $this->request(['include' => 'campaign', 'fields' => ['campaigns' => 'name']]);

        $provider->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1')], $this->relation('campaign'), $this->criteria(), $narrow);
        $provider->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1')], $this->relation('campaign'), $this->criteria(), $narrow);
        self::assertCount(1, $this->transport->sent, 'the same fieldset is answered from memory');
        self::assertSame('name', $this->transport->sent[0]->query['fields[campaigns]'] ?? null);

        $provider->fetchByIds('campaigns', ['c1'], $this->request());
        self::assertCount(2, $this->transport->sent, 'every field is more than the narrow read held');
        self::assertArrayNotHasKey('fields[campaigns]', $this->transport->sent[1]->query);

        $provider->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1')], $this->relation('campaign'), $this->criteria(), $narrow);
        self::assertCount(2, $this->transport->sent, 'a full read answers any narrower need');
    }

    #[Test]
    public function admittingIdsIsAnIdOnlyRead(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [['type' => 'campaigns', 'id' => 'c2']]];

        $admitted = $this->provider()->admitIds('campaigns', ['c1', 'c2'], $this->request());

        self::assertSame(['c2'], $admitted);
        self::assertSame('/campaigns?filter%5Bid%5D=c1%2Cc2&fields%5Bcampaigns%5D=', $this->transport->sent[0]->uri());
    }

    #[Test]
    public function aStoredToOneRendersItsIdWithoutARead(): void
    {
        $batch = $this->provider()->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1'), new LeadModel('2', null)], $this->relation('campaign'), $this->criteria(), $this->request());

        self::assertSame([], $this->transport->sent);
        self::assertSame(['c1'], self::ids($batch->for('1')->items));
        self::assertTrue($batch->has('2'));
        self::assertSame([], self::ids($batch->for('2')->items));
    }

    #[Test]
    public function anIncludedToOneIsReadByIdWithItsPathPushedDown(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [self::campaign('c1')]];

        $batch = $this->provider()->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1'), new LeadModel('2', 'c1')], $this->relation('campaign'), $this->criteria(), $this->request(['include' => 'campaign.organisation']));

        self::assertSame('/campaigns?filter%5Bid%5D=c1&include=organisation', $this->transport->sent[0]->uri());
        self::assertSame('campaign', $this->transport->sent[0]->includePath);
        self::assertSame(['c1'], self::ids($batch->for('2')->items));
    }

    #[Test]
    public function fetchOneReadsTheResourceAndACollectionIsRefused(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): ?array => \str_ends_with($request->path, '/c1') ? ['data' => self::campaign('c1')] : null;
        $this->transport->status = static fn(RemoteRequest $request): int => \str_ends_with($request->path, '/c1') ? 200 : 404;
        $context = new FederationContextHolder();
        $context->set(FederationContext::of(['Authorization' => 'Bearer held']));
        $provider = $this->provider(context: $context);

        self::assertSame('c1', $provider->fetchOne('campaigns', 'c1')?->id());
        self::assertNull($provider->fetchOne('campaigns', 'c9'));
        self::assertSame('/campaigns/c1', $this->transport->sent[0]->uri());
        self::assertSame(['Authorization' => 'Bearer held'], $this->transport->sent[0]->headers);

        $this->expectException(\LogicException::class);
        $provider->fetchCollection('campaigns', $this->criteria());
    }

    #[Test]
    public function aRefusalOfARequestBuiltFromTheDescriptorIsLoggedAsAContractMismatch(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['errors' => [['status' => '400', 'code' => 'FILTER_PARAM_UNRECOGNIZED']]];
        $this->transport->status = static fn(RemoteRequest $request): int => 400;

        try {
            $this->provider()->fetchByIds('campaigns', ['c1'], $this->request());
            self::fail('A contract mismatch was expected.');
        } catch (RemoteContractMismatch $exception) {
            self::assertSame(502, $exception->getStatusCode());
        }

        self::assertSame('error', $this->logged[0]['level'] ?? null);
    }

    #[Test]
    public function anOwnerFailureIsUnavailableAndAnAuthenticationFailurePropagates(): void
    {
        $this->transport->status = static fn(RemoteRequest $request): int => 503;
        try {
            $this->provider()->fetchByIds('campaigns', ['c1'], $this->request());
            self::fail('The owner was unavailable.');
        } catch (RemoteUnavailable $exception) {
            self::assertSame(502, $exception->getStatusCode());
        }

        $this->transport->status = static fn(RemoteRequest $request): int => 401;
        $this->expectException(AuthenticationRequired::class);
        $this->provider()->fetchByIds('campaigns', ['c2'], $this->request());
    }

    /**
     * @param array<string, string> $baseUris
     */
    private function provider(int $maxUrlLength = RemoteDataProvider::DEFAULT_MAX_URL_LENGTH, ?FederationContextHolder $context = null, array $baseUris = []): RemoteDataProvider
    {
        $logged = &$this->logged;
        $logger = new class ($logged) extends AbstractLogger {
            /**
             * @param list<array{level: string, message: string}> $logged
             */
            public function __construct(private array &$logged) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = ['level' => \is_string($level) ? $level : '', 'message' => (string) $message];
            }
        };

        return new RemoteDataProvider($this->types, $this->transport, $context ?? new FederationContextHolder(), fn(): ServerProvider => $this->servers, ['default', 'admin'], $logger, $maxUrlLength, ownerBaseUris: $baseUris);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function request(array $query = []): JsonApiRequestInterface
    {
        return new JsonApiRequest((new ServerRequest('GET', '/leads', ['Authorization' => 'Bearer caller']))
            ->withQueryParams($query)
            ->withAttribute('_jsonapi_server', 'default')
            ->withAttribute('_jsonapi_type', 'leads'));
    }

    private function criteria(?OffsetWindow $window = null): CollectionCriteria
    {
        return new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), window: $window);
    }

    private function relation(string $name): RelationInterface
    {
        $relation = $this->servers->get('default')->resourceFor('leads')->relationNamed($name);
        self::assertNotNull($relation);

        return $relation;
    }

    /**
     * @param list<string> $ids
     */
    private function parents(array $ids): ForeignKeyParents
    {
        $parents = [];
        foreach ($ids as $id) {
            $parents[$id] = new LeadModel($id, null);
        }

        return new ForeignKeyParents('leads', $parents, \array_combine($ids, $ids));
    }

    /**
     * @param class-string<AbstractResource> $lead
     */
    private function servers(int $maxPerPage = 100, string $lead = LeadResource::class): ServerProvider
    {
        $psr17 = new Psr17Factory();
        $handler = $this->createStub(OperationHandlerInterface::class);
        $resources = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return \in_array($id, [LeadResource::class, CursorLeadResource::class], true) ? new $id() : throw new \LogicException($id);
            }

            public function has(string $id): bool
            {
                return \in_array($id, [LeadResource::class, CursorLeadResource::class], true);
            }
        };

        $factories = [
            'default' => new ServerFactory(new ResourceLocator($resources, [$lead]), $psr17, $psr17, '', '1.1', $handler, maxPerPage: $maxPerPage, resourceClasses: [$lead], remoteTypes: $this->types, providers: new DataProviderRegistry([])),
            'admin' => new ServerFactory(new ResourceLocator($resources, []), $psr17, $psr17, '', '1.1', $handler, serverName: 'admin', remoteTypes: $this->types),
        ];

        return new ServerProvider(new class ($factories) implements ContainerInterface {
            /**
             * @param array<string, ServerFactory> $factories
             */
            public function __construct(private readonly array $factories) {}

            public function get(string $id): mixed
            {
                return $this->factories[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->factories[$id]);
            }
        });
    }

    private static function campaigns(): RemoteTypeDescriptor
    {
        return new RemoteTypeDescriptor(
            type: 'campaigns',
            owner: 'crm',
            relations: [new RemoteRelation('organisation', false, ['organisations'], true, ['organisations'])],
            idFilter: 'id',
            listFilters: ['id', 'lead'],
            partitions: ['lead'],
            paginator: ['strategy' => 'page', 'keys' => ['number' => 'number', 'size' => 'size']],
            filters: ['id', 'lead', 'status'],
            sorts: ['name'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function campaign(string $id): array
    {
        return ['type' => 'campaigns', 'id' => $id, 'attributes' => ['name' => 'Campaign ' . $id]];
    }

    /**
     * @param iterable<mixed> $items
     *
     * @return list<string>
     */
    private static function ids(iterable $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if ($item instanceof RemoteResourceObject) {
                $ids[] = $item->id();
            }
        }

        return $ids;
    }
}

final class RecordingTransport implements RemoteTransportInterface
{
    /** @var list<RemoteRequest> */
    public array $sent = [];

    /** @var \Closure(RemoteRequest): ?array<string, mixed> */
    public \Closure $answer;

    /** @var \Closure(RemoteRequest): int */
    public \Closure $status;

    public function __construct()
    {
        $this->answer = static fn(RemoteRequest $request): ?array => null;
        $this->status = static fn(RemoteRequest $request): int => 200;
    }

    public function send(array $requests): array
    {
        $documents = [];
        foreach ($requests as $request) {
            $this->sent[] = $request;
            $documents[] = new RemoteDocument($request, ($this->status)($request), ($this->answer)($request));
        }

        return $documents;
    }
}

final class LeadModel
{
    public function __construct(
        public string $id,
        private ?string $campaignId,
    ) {}

    public function getCampaign(): ?RemoteResourceObject
    {
        return $this->campaignId === null ? null : RemoteResourceObject::identifier('campaigns', $this->campaignId);
    }
}

final class LeadResource extends AbstractResource
{
    public static string $type = 'leads';

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('campaigns', 'campaigns', 'lead')->readOnly(),
            BelongsTo::make('campaign', 'campaigns')->readOnly(),
        ];
    }
}

final class CursorLeadResource extends AbstractResource
{
    public static string $type = 'leads';

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('campaigns', 'campaigns', 'lead')->readOnly()->paginate(CursorPaginator::make()),
        ];
    }
}
