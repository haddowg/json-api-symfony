<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use haddowg\JsonApiBundle\Tests\Functional\App\InverseRows\IrFixtures;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * `BelongsToMany::inverseOf()`: from a track, episode, mix, clip or sample to the playlists
 * whose link rows hold it, with the same assertions on every provider. Playlist 3 is hidden.
 */
abstract class InverseLinkRowsConformanceTestCase extends JsonApiFunctionalTestCase
{
    use ReadsDocuments;

    protected const string PROFILES = 'application/vnd.api+json;profile="' . CountableProfile::URI . ' ' . RelationshipQueriesProfile::URI . '"';

    #[Test]
    public function theRelatedEndpointListsTheVisibleOwnersOnceEach(): void
    {
        self::assertSame(['1', '2', '4'], $this->ids('/tracks/1/playlists'));
        self::assertSame(['4'], $this->ids('/tracks/2/playlists'));
        self::assertSame([], $this->ids('/tracks/3/playlists'));
        self::assertSame([], $this->ids('/tracks/4/playlists'));
    }

    #[Test]
    public function theRelationshipEndpointListsTheSameIdentifiers(): void
    {
        self::assertSame(['1', '2', '4'], $this->ids('/tracks/1/relationships/playlists'));
        self::assertSame([], $this->ids('/tracks/3/relationships/playlists'));
    }

    #[Test]
    public function aPageIsFullAndItsTotalCountsOnlyVisibleOwners(): void
    {
        foreach (['/tracks/1/playlists', '/tracks/1/relationships/playlists'] as $path) {
            $first = $this->read($path . '?page[size]=2&withCount=_self_');
            self::assertSame(['1', '2'], $this->idsIn($first), $path);
            self::assertSame(3, $this->at($first, 'meta', 'total'), $path);
            $second = $this->read($path . '?page[size]=2&page[number]=2&withCount=_self_');
            self::assertSame(['4'], $this->idsIn($second), $path);
        }

        self::assertSame(['1', '2'], $this->ids('/tracks/1/playlists?page[size]=2'));
        self::assertSame(['4'], $this->ids('/tracks/1/playlists?page[size]=2&page[number]=2'));
    }

    #[Test]
    public function linkageOfAPageOfParentsHoldsEachOnesOwners(): void
    {
        $document = $this->read('/tracks');
        $linkage = [];
        foreach ($this->list($document, 'data') as $track) {
            $linkage[$this->string($track, 'id')] = $this->idsIn($track, 'relationships', 'linkedPlaylists', 'data');
        }

        self::assertSame([1 => ['1', '2', '4'], 2 => ['4'], 3 => [], 4 => []], $linkage);
    }

    #[Test]
    public function aLazyInverseRendersOnlyItsLinks(): void
    {
        $relationship = $this->at($this->read('/tracks/1'), 'data', 'relationships', 'playlists');
        self::assertIsArray($relationship);
        self::assertArrayHasKey('links', $relationship);
        self::assertArrayNotHasKey('data', $relationship);
    }

    #[Test]
    public function anIncludeCarriesTheVisibleOwnersOnly(): void
    {
        $document = $this->read('/tracks?include=playlists');
        self::assertSame(['1', '2', '4'], $this->idsIn($document, 'included'));
        self::assertSame(['1', '2', '4'], $this->idsIn($document, 'data', '0', 'relationships', 'playlists', 'data'));
        self::assertSame(['4'], $this->idsIn($document, 'data', '1', 'relationships', 'playlists', 'data'));
        self::assertSame([], $this->idsIn($document, 'data', '2', 'relationships', 'playlists', 'data'));
    }

    #[Test]
    public function aNestedIncludeCrossesTheInverse(): void
    {
        $document = $this->read('/albums/1?include=tracks.playlists');
        $included = [];
        foreach ($this->list($document, 'included') as $resource) {
            $included[] = $this->string($resource, 'type') . ':' . $this->string($resource, 'id');
        }
        \sort($included);

        self::assertSame(['playlists:1', 'playlists:2', 'playlists:4', 'tracks:1', 'tracks:2'], $included);
    }

    #[Test]
    public function relationCountsCountTheVisibleOwners(): void
    {
        $counts = [];
        foreach ($this->list($this->read('/tracks?withCount=playlists'), 'data') as $track) {
            $counts[$this->string($track, 'id')] = $this->at($track, 'relationships', 'playlists', 'meta', 'total');
        }

        self::assertSame([1 => 3, 2 => 1, 3 => 0, 4 => 0], $counts);
    }

    #[Test]
    public function aRelatedQueryNarrowsOrdersAndCountsTheLinkage(): void
    {
        $document = $this->read('/tracks?include=playlists&relatedQuery[playlists][sort]=-name&withCount=playlists');
        self::assertSame(['4', '2', '1'], $this->idsIn($document, 'data', '0', 'relationships', 'playlists', 'data'));

        $document = $this->read('/tracks?include=playlists&relatedQuery[playlists][filter][name]=Bravo&withCount=playlists');
        self::assertSame(['2'], $this->idsIn($document, 'data', '0', 'relationships', 'playlists', 'data'));
        self::assertSame(1, $this->at($document, 'data', '0', 'relationships', 'playlists', 'meta', 'total'));
        self::assertSame(0, $this->at($document, 'data', '1', 'relationships', 'playlists', 'meta', 'total'));
    }

    #[Test]
    public function theOwnersTypesFiltersAndSortsApply(): void
    {
        self::assertSame(['2'], $this->ids('/tracks/1/playlists?filter[name]=Bravo'));
        self::assertSame([], $this->ids('/tracks/1/playlists?filter[name]=Covert'));
        self::assertSame(['4', '2', '1'], $this->ids('/tracks/1/playlists?sort=-name'));
        self::assertSame(['4', '2', '1'], $this->ids('/tracks/1/relationships/playlists?sort=-name'));
    }

    #[Test]
    public function itsOwnDefaultOrderAppliesAndTheForwardPositionDoesNot(): void
    {
        self::assertSame(['4', '2', '1'], $this->ids('/tracks/1/namedPlaylists'));
        self::assertSame(['4', '2', '1'], $this->idsIn($this->read('/tracks/1?include=namedPlaylists'), 'data', 'relationships', 'namedPlaylists', 'data'));
        self::assertSame(['1', '2', '4'], $this->ids('/tracks/1/playlists'));
    }

    #[Test]
    public function everyFormOfAStoredKeyMatches(): void
    {
        foreach (self::members() as $case => [$path, $expected, $type]) {
            $this->assertOwners($path, $expected, $type, $case);
        }
    }

    /**
     * @param list<string> $expected
     */
    private function assertOwners(string $path, array $expected, string $type, string $case): void
    {
        self::assertSame($expected, $this->ids($path . '/playlists'), $case);
        self::assertSame($expected, $this->idsIn($this->read($path), 'data', 'relationships', 'playlists', 'data'), $case);
        self::assertSame($expected, $this->idsIn($this->read($path . '?include=playlists'), 'included'), $case);
        self::assertSame(\count($expected), $this->at($this->read($path . '?withCount=playlists'), 'data', 'relationships', 'playlists', 'meta', 'total'), $case);
        // The collection reads every parent at once.
        $first = \rawurldecode(\substr($path, (int) \strrpos($path, '/') + 1));
        foreach ($this->list($this->read('/' . $type . '?withCount=playlists'), 'data') as $member) {
            if ($this->string($member, 'id') === $first) {
                self::assertSame($expected, $this->idsIn($member, 'relationships', 'playlists', 'data'), $case);
                self::assertSame(\count($expected), $this->at($member, 'relationships', 'playlists', 'meta', 'total'), $case);
            }
        }
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    private static function members(): iterable
    {
        yield 'a uuid kept as text, stored in both cases' => ['/episodes/' . IrFixtures::EPISODE, ['1', '2'], 'episodes'];
        yield 'a uuid kept as bytes, stored as text' => ['/mixes/' . IrFixtures::MIX, ['1'], 'mixes'];
        yield 'an encoded id, stored as its key and as its wire id' => ['/clips/clip-1', ['1', '2'], 'clips'];
        yield 'an encoded id no row holds' => ['/clips/clip-2', [], 'clips'];
        yield 'an alternate key' => ['/samples/kick', ['1', '2'], 'samples'];
        yield 'an alternate key equal to another member\'s primary key' => ['/samples/1', ['4'], 'samples'];
    }

    #[Test]
    public function theRowWithTheLowestIdGivesTheOwnersPivot(): void
    {
        $expected = [
            '1' => ['position' => 3, 'addedAt' => '2026-01-03T10:00:00+01:00', 'note' => 'first', 'caption' => 'Alpha > One @3'],
            '2' => ['position' => 1, 'addedAt' => '2026-01-01T10:00:00+01:00', 'note' => 'opener', 'caption' => 'Bravo > One @1'],
            '4' => ['position' => 2, 'addedAt' => '2026-01-02T10:00:00+01:00', 'note' => null, 'caption' => 'Delta > One @2'],
        ];

        self::assertSame($expected, $this->pivots($this->read('/tracks/1/playlists'), 'data'));
        self::assertSame($expected, $this->pivots($this->read('/tracks/1/relationships/playlists'), 'data'));
        self::assertSame($expected, $this->pivots($this->read('/tracks/1'), 'data', 'relationships', 'linkedPlaylists', 'data'));
        self::assertSame($expected, $this->pivots($this->read('/tracks/1?include=playlists'), 'data', 'relationships', 'playlists', 'data'));
        self::assertSame($expected, $this->pivots($this->read('/tracks?include=playlists'), 'data', '0', 'relationships', 'playlists', 'data'));
        foreach ($this->list($this->read('/albums/1?include=tracks.playlists'), 'included') as $resource) {
            if ($this->string($resource, 'type') === 'tracks' && $this->string($resource, 'id') === '1') {
                self::assertSame($expected, $this->pivots($resource, 'relationships', 'playlists', 'data'));
            }
        }
        // The other key forms pick their row the same way.
        self::assertSame(4, $this->pivots($this->read('/episodes/' . IrFixtures::EPISODE . '/playlists'), 'data')['1']['position'] ?? null);
        self::assertSame(4, $this->pivots($this->read('/episodes'), 'data', '0', 'relationships', 'playlists', 'data')['1']['position'] ?? null);
        self::assertSame(7, $this->pivots($this->read('/clips/clip-1/playlists'), 'data')['1']['position'] ?? null);
        self::assertSame(7, $this->pivots($this->read('/clips'), 'data', '0', 'relationships', 'playlists', 'data')['1']['position'] ?? null);
    }

    #[Test]
    public function oneRowRendersOnePivotFromBothEnds(): void
    {
        self::assertSame($this->forwardPivot('2', '1'), $this->pivots($this->read('/tracks/1/playlists'), 'data')['2']);
        // Its note is hidden from track 2.
        self::assertSame($this->forwardPivot('4', '2'), $this->pivots($this->read('/tracks/2/playlists'), 'data')['4']);
    }

    private function forwardPivot(string $playlist, string $track): mixed
    {
        foreach ($this->list($this->read('/playlists/' . $playlist . '/items'), 'data') as $member) {
            if ($this->string($member, 'type') === 'tracks' && $this->string($member, 'id') === $track) {
                return $this->at($member, 'meta', 'pivot');
            }
        }
        self::fail(\sprintf('Playlist %s lists no track %s.', $playlist, $track));
    }

    #[Test]
    public function aPivotFieldHiddenFromItsMemberIsHiddenFromBothEnds(): void
    {
        self::assertSame(
            ['position', 'addedAt', 'caption'],
            \array_keys($this->pivots($this->read('/tracks/2/playlists'), 'data')['4']),
        );
        self::assertSame(
            ['position', 'addedAt', 'caption'],
            \array_keys($this->pivots($this->read('/tracks/2'), 'data', 'relationships', 'linkedPlaylists', 'data')['4']),
        );
    }

    #[Test]
    public function aFilterCrossesTheInverse(): void
    {
        foreach (self::filters() as $case => [$path, $expected]) {
            self::assertSame($expected, $this->ids($path), $case);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    private static function filters(): iterable
    {
        yield 'in a visible playlist' => ['/tracks?filter[inPlaylist]=1', ['1', '2']];
        yield 'in no visible playlist' => ['/tracks?filter[unlisted]=1', ['3', '4']];
        yield 'through a hidden inverse' => ['/tracks?filter[internal]=1', ['1', '2']];
        yield 'a playlist field' => ['/tracks?filter[playlistName]=Delta', ['1', '2']];
        yield 'a hidden playlist\'s field' => ['/tracks?filter[playlistName]=Covert', []];
        yield 'playlist ids' => ['/tracks?filter[playlists]=2,4', ['1', '2']];
        yield 'a hidden playlist\'s id' => ['/tracks?filter[playlists]=3', []];
        yield 'both at once' => ['/tracks?filter[playlistName]=Bravo&filter[inPlaylist]=1', ['1']];
        yield 'after another relation' => ['/albums?filter[playlistName]=Delta', ['1']];
        yield 'after another relation, hidden' => ['/albums?filter[playlistName]=Covert', []];
        yield 'existence after another relation' => ['/albums?filter[listed]=1', ['1']];
        yield 'a uuid kept as text' => ['/episodes?filter[playlistName]=Alpha', [IrFixtures::EPISODE]];
        yield 'a uuid kept as text, no match' => ['/episodes?filter[unlisted]=1', []];
        yield 'a uuid kept as bytes' => ['/mixes?filter[inPlaylist]=1', [IrFixtures::MIX]];
        yield 'a uuid kept as bytes, hidden' => ['/mixes?filter[playlistName]=Covert', []];
        yield 'an encoded id, stored as its wire id' => ['/clips?filter[playlistName]=Bravo', ['clip-1']];
        yield 'an encoded id, none' => ['/clips?filter[unlisted]=1', ['clip-2']];
        yield 'an alternate key' => ['/samples?filter[playlistName]=Bravo', ['kick']];
        yield 'an alternate key that reads like a primary key' => ['/samples?filter[playlistName]=Delta', ['1']];
    }

    #[Test]
    public function anActionsFilterCrossesTheInverse(): void
    {
        foreach (['filter[inPlaylist]=1' => 2, 'filter[playlistName]=Bravo' => 1, 'filter[playlistName]=Covert' => 0] as $filter => $matched) {
            $response = $this->handle('/tracks/-actions/tally?' . $filter, 'POST');
            self::assertSame(200, $response->getStatusCode(), $filter . ': ' . $response->getContent());
            self::assertSame($matched, $this->at($this->decode($response), 'meta', 'matched'), $filter);
        }
    }

    #[Test]
    public function aCursorPageWalksTheOwners(): void
    {
        foreach (['/tracks/1/pagedPlaylists', '/tracks/1/relationships/pagedPlaylists'] as $path) {
            $first = $this->read($path . '?page[size]=2');
            self::assertSame(['1', '2'], $this->idsIn($first), $path);
            self::assertCount(2, \array_filter($this->pivots($first, 'data')), $path);
            $second = $this->read($this->href($first, 'next'));
            self::assertSame(['4'], $this->idsIn($second), $path);
            $links = $this->at($second, 'links');
            self::assertIsArray($links);
            self::assertNull($links['next'] ?? null, $path);
            self::assertSame(['1', '2'], $this->idsIn($this->read($this->href($second, 'prev'))), $path);

            $descending = $this->read($path . '?page[size]=2&sort=-name');
            self::assertSame(['4', '2'], $this->idsIn($descending), $path);
            self::assertSame(['1'], $this->idsIn($this->read($this->href($descending, 'next'))), $path);
        }
        self::assertSame(['1', '2', '4'], $this->idsIn($this->read('/tracks?include=pagedPlaylists'), 'data', '0', 'relationships', 'pagedPlaylists', 'data'));
    }

    /**
     * The path and query of a pagination link.
     *
     * @param array<string, mixed> $document
     */
    protected function href(array $document, string $link): string
    {
        $value = $this->at($document, 'links', $link);
        $href = \is_array($value) ? $value['href'] ?? null : $value;
        self::assertIsString($href);

        return \str_replace('https://example.test', '', $href);
    }

    #[Test]
    #[Group('spec:openapi')]
    public function openApiDocumentsAReadOnlyRelationWithTheForwardPivot(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $document = $factory->forServer()->toArray();

        $paths = $this->at($document, 'paths');
        self::assertIsArray($paths);
        self::assertSame(['get'], self::operations($paths['/tracks/{id}/relationships/playlists'] ?? null));
        self::assertSame(['get'], self::operations($paths['/tracks/{id}/playlists'] ?? null));

        $schemas = $this->at($document, 'components', 'schemas');
        self::assertIsArray($schemas);
        foreach ($schemas as $name => $schema) {
            if (\preg_match('/^Tracks(Create|Update)/', (string) $name) === 1) {
                self::assertStringNotContainsString('laylists', \json_encode($schema, \JSON_THROW_ON_ERROR), (string) $name);
            }
        }

        $forward = $this->at($schemas, 'PlaylistsItemsPivot');
        foreach (['TracksPlaylistsPivot', 'EpisodesPlaylistsPivot', 'MixesPlaylistsPivot', 'ClipsPlaylistsPivot'] as $name) {
            self::assertSame($forward, $this->at($schemas, $name), $name);
        }
    }

    /**
     * @return list<string>
     */
    private static function operations(mixed $path): array
    {
        self::assertIsArray($path);

        return \array_values(\array_intersect(\array_map(\strval(...), \array_keys($path)), ['get', 'post', 'patch', 'delete']));
    }

    #[Test]
    public function everyMutationIsRefused(): void
    {
        $body = ['data' => [['type' => 'playlists', 'id' => '2']]];
        foreach (['PATCH', 'POST', 'DELETE'] as $method) {
            $response = $this->handle('/tracks/2/relationships/playlists', $method, $body);
            self::assertSame(403, $response->getStatusCode(), $method . ': ' . $response->getContent());
        }

        // A create or update ignores a read-only relationship it sends, as it does any other.
        $response = $this->handle('/tracks/2', 'PATCH', ['data' => ['type' => 'tracks', 'id' => '2', 'attributes' => ['title' => 'Renamed'], 'relationships' => ['playlists' => $body]]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['4'], $this->idsIn($this->decode($response), 'data', 'relationships', 'linkedPlaylists', 'data'));
        self::assertSame(['4'], $this->ids('/tracks/2/playlists'));
    }

    #[Test]
    public function anAtomicOperationCanNotWriteItAndRendersIt(): void
    {
        $refused = $this->atomic([['op' => 'add', 'ref' => ['type' => 'tracks', 'id' => '2', 'relationship' => 'playlists'], 'data' => [['type' => 'playlists', 'id' => '2']]]]);
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());

        $response = $this->atomic([['op' => 'update', 'ref' => ['type' => 'tracks', 'id' => '2'], 'data' => ['type' => 'tracks', 'id' => '2', 'attributes' => ['title' => 'Renamed'], 'relationships' => ['playlists' => ['data' => []]]]]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $document = $this->decode($response);
        self::assertSame(['4'], $this->idsIn($document, 'atomic:results', '0', 'data', 'relationships', 'linkedPlaylists', 'data'));
        self::assertSame(['4'], $this->ids('/tracks/2/playlists'));
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    private function atomic(array $operations): \Symfony\Component\HttpFoundation\Response
    {
        $type = 'application/vnd.api+json;ext="https://jsonapi.org/ext/atomic"';
        $kernel = static::$kernel;
        self::assertNotNull($kernel);
        $request = \Symfony\Component\HttpFoundation\Request::create('/operations', 'POST', server: ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => $type], content: \json_encode(['atomic:operations' => $operations], \JSON_THROW_ON_ERROR));
        $response = $kernel->handle($request);
        $this->restoreHandlers();

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    protected function read(string $path, string $accept = self::PROFILES): array
    {
        $response = $this->handle($path, extraServer: ['HTTP_ACCEPT' => $accept]);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $this->decode($response);
    }

    /**
     * @return list<string>
     */
    protected function ids(string $path): array
    {
        return $this->idsIn($this->read($path));
    }

    /**
     * The ids of the resources or identifiers at `$path`, `data` when none is given.
     *
     * @return list<string>
     */
    protected function idsIn(mixed $document, string ...$path): array
    {
        return \array_map(fn(mixed $member): string => $this->string($member, 'id'), $this->list($document, ...($path === [] ? ['data'] : $path)));
    }

    /**
     * Each member's `meta.pivot`, by its id.
     *
     * @return array<array-key, array<array-key, mixed>>
     */
    protected function pivots(mixed $document, string ...$path): array
    {
        $pivots = [];
        foreach ($this->list($document, ...$path) as $member) {
            $pivot = $this->at($member, 'meta', 'pivot');
            self::assertIsArray($pivot);
            $pivots[$this->string($member, 'id')] = $pivot;
        }

        return $pivots;
    }
}
