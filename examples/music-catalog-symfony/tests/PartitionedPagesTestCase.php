<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Tests;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorPaginationProfile;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\PartitionedWindow;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\PartitionedPagesProfile;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineDataProvider;
use haddowg\JsonApiBundle\DataProvider\PartitionCriteria;
use haddowg\JsonApiBundle\Examples\MusicCatalog\DataFixtures\SeedManifest;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\Playlist;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Entity\Track;
use haddowg\JsonApiBundle\Examples\MusicCatalog\Query\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Test;

/**
 * Partitioned pages on `GET /tracks`, which partitions by `album` (a to-one) and by
 * `playlist` (a many-to-many, so one track can sit in two partitions).
 *
 * The seed puts tracks 1, 2 and 3 on album 1 and track 4 on album 2; album 3 is
 * unpublished, so the albums scope hides it. Track 2 is explicit, which the `tracks`
 * default filter hides. On top of the seed this suite adds a second playlist holding
 * tracks 1, 3 and 4, so track 1 is on both playlists.
 *
 * Each case runs on both Doctrine paths: one `ROW_NUMBER` query across the partitions,
 * and the per-partition reads `json_api.doctrine.window_functions: false` falls back to.
 */
abstract class PartitionedPagesTestCase extends MusicCatalogKernelTestCase
{
    protected const string MORNING = SeedManifest::OWNED_PLAYLIST_ID;

    protected const string EVENING = '00000000-0000-4000-8000-000000000002';

    protected const string MISSING = '00000000-0000-4000-8000-000000000099';

    private QueryCountingLogger $queries;

    /**
     * Whether the kernel reads every partition in one windowed query.
     */
    abstract protected function windowFunctions(): bool;

    protected function afterBoot(): void
    {
        parent::afterBoot();

        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        $evening = new Playlist(id: self::EVENING, title: 'Evening Mix', slug: 'evening-mix', public: true);
        $entityManager->persist($evening);
        foreach ([1, 3, 4] as $id) {
            $track = $entityManager->find(Track::class, $id);
            \assert($track instanceof Track);
            $track->playlists->add($evening);
        }
        $entityManager->flush();
        $entityManager->clear();

        $logger = static::getContainer()->get(QueryCountingLogger::class);
        \assert($logger instanceof QueryCountingLogger);
        $this->queries = $logger;
        $this->queries->reset();
    }

    #[Test]
    public function eachAlbumGetsItsOwnFirstPage(): void
    {
        $document = $this->fetch('/tracks?filter[album]=2,1&page[partition]=album&page[size]=1');

        self::assertSame(['4', '1'], $this->ids($document));
        self::assertSame([
            '2' => ['ids' => ['4'], 'page' => ['currentPage' => 1, 'perPage' => 1, 'from' => 1, 'to' => 1]],
            '1' => ['ids' => ['1'], 'page' => ['currentPage' => 1, 'perPage' => 1, 'from' => 1, 'to' => 1]],
        ], $this->partitions($document));
        self::assertSame(['self'], \array_keys($this->links($document)));
    }

    #[Test]
    public function theCollectionIsReadOncePerPageWithWindowFunctions(): void
    {
        $this->fetch('/tracks?filter[album]=2,1&page[partition]=album');

        $windowed = \array_filter($this->queries->queries(), static fn(string $sql): bool => \str_contains($sql, 'ROW_NUMBER() OVER (PARTITION BY'));
        self::assertCount($this->windowFunctions() ? 1 : 0, $windowed, \implode("\n", $this->queries->queries()));
    }

    #[Test]
    public function anEmptyPartitionStillGetsAnEntry(): void
    {
        // Album 3 exists but the albums scope hides it, and album 99 doesn't exist.
        $document = $this->fetch('/tracks?filter[album]=3,1,99&page[partition]=album');

        self::assertSame(['1', '3'], $this->ids($document));
        $partitions = $this->partitions($document);
        self::assertSame(['3', '1', '99'], \array_map(strval(...), \array_keys($partitions)));
        self::assertSame([], $partitions['3']['ids'] ?? null);
        self::assertSame(['1', '3'], $partitions['1']['ids'] ?? null);
        self::assertSame([], $partitions['99']['ids'] ?? null);
    }

    #[Test]
    public function theSortAppliesWithinEachPartition(): void
    {
        $document = $this->fetch('/tracks?filter[album]=1,2&page[partition]=album&sort=-title');

        self::assertSame(['3', '1'], $this->partitions($document)['1']['ids'] ?? null);
        self::assertSame(['4'], $this->partitions($document)['2']['ids'] ?? null);
        self::assertSame(['3', '1', '4'], $this->ids($document));
    }

    #[Test]
    public function aLaterPageIsThatPageOfEveryPartition(): void
    {
        $document = $this->fetch('/tracks?filter[album]=1,2&page[partition]=album&page[number]=2&page[size]=1');

        $partitions = $this->partitions($document);
        self::assertSame(['3'], $partitions['1']['ids'] ?? null);
        self::assertSame(2, $partitions['1']['page']['currentPage'] ?? null);
        self::assertSame([], $partitions['2']['ids'] ?? null);
        self::assertSame(['3'], $this->ids($document));
    }

    #[Test]
    public function aTrackOnTwoPlaylistsIsInBothPartitionsAndInDataOnce(): void
    {
        $document = $this->fetch(\sprintf('/tracks?filter[playlist]=%s,%s&page[partition]=playlist', self::EVENING, self::MORNING));

        $partitions = $this->partitions($document);
        self::assertSame(['1', '3', '4'], $partitions[self::EVENING]['ids'] ?? null);
        // Track 2 is on the morning playlist too, but the explicit default hides it.
        self::assertSame(['1'], $partitions[self::MORNING]['ids'] ?? null);
        self::assertSame(['1', '3', '4'], $this->ids($document));
    }

    #[Test]
    public function includesLoadOverTheUnion(): void
    {
        $document = $this->fetch(\sprintf('/tracks?filter[playlist]=%s,%s&page[partition]=playlist&include=album', self::MORNING, self::EVENING));

        $included = $document['included'] ?? null;
        self::assertIsArray($included);
        $albums = \array_map(static fn(mixed $resource): string => \is_array($resource) && \is_string($resource['id'] ?? null) ? $resource['id'] : '', $included);
        \sort($albums);
        self::assertSame(['1', '2'], $albums);
    }

    #[Test]
    public function aCursorStrategyServesTheFirstPageOfEachPartition(): void
    {
        $response = $this->handle('/tracks?filter[album]=1,2&page[partition]=album&page[kind]=cursor&page[size]=1');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString(CursorPaginationProfile::URI, (string) $response->headers->get('Content-Type'));
        $partitions = $this->partitions($this->decode($response));
        self::assertSame(['ids' => ['1'], 'page' => ['perPage' => 1, 'from' => '1', 'to' => '1', 'hasMore' => true]], $partitions['1'] ?? null);
        self::assertSame(['ids' => ['4'], 'page' => ['perPage' => 1, 'from' => '4', 'to' => '4', 'hasMore' => false]], $partitions['2'] ?? null);
    }

    #[Test]
    public function aCursorBesideThePartitionIsRefused(): void
    {
        $this->assertRefused('/tracks?filter[album]=1&page[partition]=album&page[kind]=cursor&page[after]=abc', 'PAGE_PARTITION_CURSOR_UNSUPPORTED');
    }

    #[Test]
    public function moreValuesThanTheCapAreRefused(): void
    {
        // The example caps a partitioned page at five values.
        $this->fetch('/tracks?filter[album]=1,2,3,4,5&page[partition]=album');
        $this->assertRefused('/tracks?filter[album]=1,2,3,4,5,6&page[partition]=album', 'PAGE_PARTITION_LIMIT_EXCEEDED');
    }

    #[Test]
    public function thePartitionNeedsItsFilter(): void
    {
        $this->assertRefused('/tracks?page[partition]=album', 'PAGE_PARTITION_FILTER_MISSING');
    }

    #[Test]
    public function anUndeclaredKeyIsRefused(): void
    {
        $this->assertRefused('/tracks?filter[title]=a&page[partition]=title', 'PAGE_PARTITION_UNRECOGNIZED');
    }

    #[Test]
    public function relatedAndRelationshipReadsIgnoreThePartition(): void
    {
        foreach ([
            '/albums/1/tracks?filter[album]=1&page[partition]=album',
            '/albums/1/relationships/tracks?filter[album]=1&page[partition]=album',
            \sprintf('/playlists/%s/tracks?filter[playlist]=%s&page[partition]=playlist', self::EVENING, self::EVENING),
        ] as $uri) {
            $response = $this->handle($uri);
            self::assertSame(200, $response->getStatusCode(), $uri . ': ' . $response->getContent());
            $document = $this->decode($response);
            $meta = $document['meta'] ?? [];
            self::assertIsArray($meta);
            self::assertArrayNotHasKey('partitions', $meta, $uri);
        }
    }

    /**
     * The partitioned responses the Laravel adapter's music catalog renders byte for byte,
     * on the same seed plus the evening playlist this suite adds. Set
     * `UPDATE_PARTITION_DOCUMENTS=1` to rewrite them, and read the diff.
     */
    #[Test]
    public function everyResponseIsItsSharedDocument(): void
    {
        $countable = ['HTTP_ACCEPT' => 'application/vnd.api+json;profile="' . CountableProfile::URI . '"'];
        foreach ([
            // A counted page per playlist: track 1 is on both, and the third playlist doesn't exist.
            'counted' => [\sprintf('/tracks?filter[playlist]=%s,%s,%s&page[partition]=playlist&page[size]=2&withCount=_self_', self::EVENING, self::MORNING, self::MISSING), $countable],
            'cursor' => ['/tracks?filter[album]=1,2,3&page[partition]=album&page[kind]=cursor&page[size]=1', []],
        ] as $name => [$uri, $server]) {
            $response = $this->handle($uri, 'GET', null, $server);
            self::assertSame(200, $response->getStatusCode(), $uri . ': ' . $response->getContent());

            $file = \dirname(__DIR__) . '/documents/partitioned-pages/' . $name . '.json';
            if (\getenv('UPDATE_PARTITION_DOCUMENTS') === '1') {
                if (!\is_dir(\dirname($file))) {
                    \mkdir(\dirname($file), 0o777, true);
                }
                \file_put_contents($file, (string) $response->getContent());
            }

            self::assertFileExists($file);
            self::assertSame(\file_get_contents($file), $response->getContent(), $uri);
        }
    }

    #[Test]
    public function theProviderCountsEachPartitionOfARootColumn(): void
    {
        // A filter on the root's own album column, rather than through the relation,
        // and no explicit default, so all three of album 1's tracks count.
        $provider = static::getContainer()->get(DoctrineDataProvider::class);
        \assert($provider instanceof DoctrineDataProvider);

        $result = $provider->fetchPartitioned('tracks', PartitionCriteria::of(
            new CollectionCriteria(
                new QueryParameters([], [], [], ['albumColumn' => '2,1,3'], []),
                filters: [WhereIn::make('albumColumn', 'album')->acceptsList()->build()],
                wantsCount: true,
            ),
            new PartitionedWindow('albumColumn', ['2', '1', '3'], new OffsetWindow(0, 2)),
        ));

        $ids = static fn(iterable $items): array => \array_map(static fn(object $track): int => $track instanceof Track ? (int) $track->id : 0, [...$items]);
        self::assertSame([1, 2], $ids($result->partition('1')->items));
        self::assertSame(3, $result->partition('1')->total);
        self::assertSame([4], $ids($result->partition('2')->items));
        self::assertSame(1, $result->partition('2')->total);
        self::assertSame([], $ids($result->partition('3')->items));
        self::assertSame(0, $result->partition('3')->total);

        $counted = \array_filter($this->queries->queries(), static fn(string $sql): bool => \str_contains($sql, 'COUNT(*) OVER (PARTITION BY'));
        self::assertCount($this->windowFunctions() ? 1 : 0, $counted);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(string $uri): array
    {
        $response = $this->handle($uri);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString(PartitionedPagesProfile::URI, (string) $response->headers->get('Content-Type'));

        return $this->decode($response);
    }

    private function assertRefused(string $uri, string $code): void
    {
        $response = $this->handle($uri);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);
        $error = $errors[0] ?? null;
        self::assertIsArray($error);
        self::assertSame($code, $error['code'] ?? null);
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function ids(array $document): array
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);

        return \array_map(static fn(mixed $resource): string => \is_array($resource) && \is_string($resource['id'] ?? null) ? $resource['id'] : '', \array_values($data));
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<array-key, array{ids?: list<string>, page?: array<string, mixed>}>
     */
    private function partitions(array $document): array
    {
        $meta = $document['meta'] ?? null;
        self::assertIsArray($meta);
        $partitions = $meta['partitions'] ?? null;
        self::assertIsArray($partitions);

        /** @var array<array-key, array{ids?: list<string>, page?: array<string, mixed>}> $partitions */
        return $partitions;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private function links(array $document): array
    {
        $links = $document['links'] ?? null;
        self::assertIsArray($links);
        unset($links['describedby']);

        /** @var array<string, mixed> $links */
        return $links;
    }
}
