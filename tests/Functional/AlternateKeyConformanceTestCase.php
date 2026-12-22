<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkFixtures;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Types whose `Id` reads a unique `identifier` column rather than the primary key, beside
 * a type keyed by its primary key: every lookup, filter, sort, linkage, include and write
 * takes the identifier, while foreign keys and stored morph pairs hold the primary key
 * unless a relation stores alternate keys. Asserted identically on the Doctrine
 * ({@see DoctrineAlternateKeyTest}) and in-memory ({@see InMemoryAlternateKeyTest}) kernels.
 * The artist named `Hidden` is hidden by a Doctrine extension only, so these assertions
 * leave it out and the Doctrine test covers the scope.
 */
#[Group('spec:crud')]
abstract class AlternateKeyConformanceTestCase extends JsonApiFunctionalTestCase
{
    #[Test]
    public function aResourceIsFetchedByItsAlternateKeyAndNeverByItsPrimaryKey(): void
    {
        self::assertSame(AkFixtures::ADA, $this->data('/ak-artists/' . AkFixtures::ADA)['id'] ?? null);
        self::assertSame(AkFixtures::album(1), $this->data('/ak-albums/' . AkFixtures::album(1))['id'] ?? null);
        self::assertSame(404, $this->handle('/ak-artists/1')->getStatusCode());
        self::assertSame('l1', $this->data('/ak-labels/l1')['id'] ?? null);
    }

    #[Test]
    public function aUuidAlternateKeyMatchesInEitherCase(): void
    {
        self::assertSame(AkFixtures::BIX, $this->data('/ak-artists/' . AkFixtures::BIX)['id'] ?? null);
        self::assertSame(AkFixtures::BIX, $this->data('/ak-artists/' . \strtoupper(AkFixtures::BIX))['id'] ?? null);
        self::assertSame(AkFixtures::ADA, $this->data('/ak-artists/' . \strtoupper(AkFixtures::ADA))['id'] ?? null);
        self::assertSame($this->sorted([AkFixtures::ADA, AkFixtures::BIX]), $this->sortedIds('/ak-artists?filter[id]=' . \strtoupper(AkFixtures::ADA) . ',' . AkFixtures::BIX));
    }

    #[Test]
    public function idFiltersAndTheIdSortCompareTheAlternateKey(): void
    {
        $visible = AkFixtures::ADA . ',' . AkFixtures::BIX . ',' . AkFixtures::CY;
        self::assertSame($this->sorted([AkFixtures::ADA, AkFixtures::CY]), $this->sortedIds('/ak-artists?filter[id]=' . AkFixtures::ADA . ',' . AkFixtures::CY));
        self::assertSame($this->sorted([AkFixtures::BIX, AkFixtures::CY]), $this->sortedIds('/ak-artists?filter[id]=' . $visible . '&filter[notId]=' . AkFixtures::ADA));
        self::assertSame([], $this->ids('/ak-artists?filter[id]=1,2'));
        self::assertSame([AkFixtures::CY, AkFixtures::ADA, AkFixtures::BIX], $this->ids('/ak-artists?filter[id]=' . $visible . '&sort=id'));
        self::assertSame([AkFixtures::BIX, AkFixtures::ADA, AkFixtures::CY], $this->ids('/ak-artists?filter[id]=' . $visible . '&sort=-id'));
        self::assertSame([AkFixtures::album(1), AkFixtures::album(2)], $this->ids('/ak-albums?filter[id]=' . AkFixtures::album(2) . ',' . AkFixtures::album(1) . '&sort=id'));
    }

    #[Test]
    public function cursorPagesSortedByIdFollowTheAlternateKey(): void
    {
        $visible = AkFixtures::ADA . ',' . AkFixtures::BIX . ',' . AkFixtures::CY;
        foreach (['id' => [AkFixtures::CY, AkFixtures::ADA, AkFixtures::BIX], '-id' => [AkFixtures::BIX, AkFixtures::ADA, AkFixtures::CY]] as $sort => $expected) {
            $seen = [];
            $path = '/ak-artists?sort=' . $sort . '&page[size]=1&filter[id]=' . $visible;
            for ($i = 0; $i < 5 && $path !== null; ++$i) {
                $document = $this->document($path);
                \array_push($seen, ...\array_keys($this->rowsOf($document)));
                $links = $document['links'] ?? null;
                $next = \is_array($links) ? $links['next'] ?? null : null;
                $href = \is_array($next) ? ($next['href'] ?? null) : $next;
                $path = \is_string($href) ? \substr($href, \strlen('https://example.test')) : null;
            }
            self::assertSame($expected, $seen, $sort);
        }
    }

    #[Test]
    public function relationshipFiltersAndSortsCompareTheRelatedAlternateKey(): void
    {
        self::assertSame($this->sorted([AkFixtures::album(1), AkFixtures::album(5)]), $this->sortedIds('/ak-albums?filter[artist]=' . AkFixtures::ADA));
        self::assertSame($this->sorted([AkFixtures::album(2), AkFixtures::album(6)]), $this->sortedIds('/ak-albums?filter[artist]=' . \strtoupper(AkFixtures::BIX)));
        self::assertSame([], $this->ids('/ak-albums?filter[artist]=1'));
        self::assertSame($this->sorted([AkFixtures::album(2), AkFixtures::album(3)]), $this->sortedIds('/ak-albums?filter[features]=' . AkFixtures::ADA));
        self::assertSame([AkFixtures::album(5)], $this->ids('/ak-albums?filter[artistName]=Ada&filter[id]=' . AkFixtures::album(5)));

        self::assertSame(
            [AkFixtures::album(4), AkFixtures::album(1), AkFixtures::album(5), AkFixtures::album(2), AkFixtures::album(6)],
            $this->ids('/ak-albums?filter[id]=' . self::visibleAlbums() . '&sort=artistId,title'),
        );
    }

    #[Test]
    public function linkageRendersTheRelatedAlternateKeysAndLeavesOutHiddenTargets(): void
    {
        $first = $this->data('/ak-albums/' . AkFixtures::album(1));
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::ADA], $this->linkage($first, 'artist'));
        self::assertSame(['type' => 'ak-labels', 'id' => 'l1'], $this->linkage($first, 'label'));
        self::assertSame([['type' => 'ak-artists', 'id' => AkFixtures::BIX]], $this->linkage($first, 'features'));

        $second = $this->data('/ak-albums/' . AkFixtures::album(2));
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::BIX], $this->linkage($second, 'artist'));
        self::assertSame($this->sorted([AkFixtures::ADA, AkFixtures::CY]), $this->sorted($this->idsOf($this->listLinkage($second, 'features'))));

        $albums = $this->rows('/ak-albums');
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::CY], $this->linkage($albums[AkFixtures::album(4)] ?? [], 'artist'));
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::BIX], $this->linkage($albums[AkFixtures::album(6)] ?? [], 'artist'));
    }

    #[Test]
    public function includesAndRelatedReadsPartitionByTheAlternateKey(): void
    {
        $document = $this->document('/ak-albums?include=artist,features,label&filter[id]=' . self::visibleAlbums());
        self::assertSame(
            $this->sorted(['ak-artists:' . AkFixtures::CY, 'ak-artists:' . AkFixtures::ADA, 'ak-artists:' . AkFixtures::BIX, 'ak-labels:l1', 'ak-labels:l2']),
            $this->sorted($this->includedKeys($document)),
        );

        $artists = $this->rowsOf($this->document('/ak-artists?include=albums'));
        self::assertSame([AkFixtures::album(1), AkFixtures::album(5)], $this->idsOf($this->listLinkage($artists[AkFixtures::ADA] ?? [], 'albums')));
        self::assertSame([AkFixtures::album(2), AkFixtures::album(6)], $this->idsOf($this->listLinkage($artists[AkFixtures::BIX] ?? [], 'albums')));
        self::assertSame([AkFixtures::album(4)], $this->idsOf($this->listLinkage($artists[AkFixtures::CY] ?? [], 'albums')));

        $linkageOnly = $this->rowsOf($this->document('/ak-artists'));
        self::assertSame([AkFixtures::album(1), AkFixtures::album(5)], $this->idsOf($this->listLinkage($linkageOnly[AkFixtures::ADA] ?? [], 'albums')));

        self::assertSame([AkFixtures::album(1), AkFixtures::album(5)], $this->ids('/ak-artists/' . AkFixtures::ADA . '/albums'));
        self::assertSame([AkFixtures::album(1), AkFixtures::album(5)], $this->ids('/ak-artists/' . AkFixtures::ADA . '/relationships/albums'));
        self::assertSame(AkFixtures::BIX, $this->data('/ak-albums/' . AkFixtures::album(2) . '/artist')['id'] ?? null);
        self::assertSame([AkFixtures::BIX], $this->ids('/ak-albums/' . AkFixtures::album(1) . '/relationships/features'));
    }

    #[Test]
    public function aToOneToAnUnscopedAlternateKeyTypeRendersItsAlternateKey(): void
    {
        $plays = $this->rows('/ak-plays');
        self::assertSame(['type' => 'ak-albums', 'id' => AkFixtures::album(1)], $this->linkage($plays['1'] ?? [], 'album'));
        self::assertSame(['type' => 'ak-albums', 'id' => AkFixtures::album(4)], $this->linkage($plays['4'] ?? [], 'album'));
        self::assertNull($this->linkage($plays['6'] ?? [], 'album'));
        self::assertSame(
            ['ak-albums:' . AkFixtures::album(1), 'ak-albums:' . AkFixtures::album(2)],
            $this->sorted($this->includedKeys($this->document('/ak-plays?include=album&filter[id]=1,2,5'))),
        );
    }

    #[Test]
    public function aForeignKeyHoldingThePrimaryKeyReadsAndWritesByTheParent(): void
    {
        self::assertSame(['1', '2'], $this->ids('/ak-artists/' . AkFixtures::ADA . '/reviews'));
        $artists = $this->rowsOf($this->document('/ak-artists?include=reviews&filter[id]=' . AkFixtures::ADA . ',' . AkFixtures::BIX . ',' . AkFixtures::CY));
        self::assertSame(['1', '2'], $this->idsOf($this->listLinkage($artists[AkFixtures::ADA] ?? [], 'reviews')));
        self::assertSame(['3'], $this->idsOf($this->listLinkage($artists[AkFixtures::BIX] ?? [], 'reviews')));
        self::assertSame([], $this->listLinkage($artists[AkFixtures::CY] ?? [], 'reviews'));

        $response = $this->handle('/ak-artists/' . AkFixtures::CY . '/relationships/reviews', 'POST', ['data' => [['type' => 'ak-reviews', 'id' => '4']]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame(['4'], $this->ids('/ak-artists/' . AkFixtures::CY . '/reviews'));
        $this->assertStoredPair('ak_review', 4, 'artistId', 4, AkFixtures::CY);
    }

    #[Test]
    public function pivotLinkageRendersTheSameWhetherOrNotTheMembersLoad(): void
    {
        $linkageOnly = $this->linkage($this->data('/ak-albums/' . AkFixtures::album(1)), 'credited');
        $included = $this->linkage($this->data('/ak-albums/' . AkFixtures::album(1) . '?include=credited'), 'credited');
        self::assertSame(\json_encode($included), \json_encode($linkageOnly));

        self::assertIsArray($linkageOnly);
        self::assertSame([AkFixtures::BIX, AkFixtures::CY], $this->idsOf($this->listLinkage($this->data('/ak-albums/' . AkFixtures::album(1)), 'credited')));
        $first = $linkageOnly[0] ?? null;
        self::assertIsArray($first);
        self::assertSame(['pivot'], \array_keys((array) ($first['meta'] ?? [])));
        $firstMeta = $first['meta'] ?? null;
        self::assertIsArray($firstMeta);
        $pivot = $firstMeta['pivot'] ?? null;
        self::assertIsArray($pivot);
        self::assertSame(['role', 'since', 'weight'], \array_keys($pivot));
        self::assertSame('producer', $pivot['role']);
        self::assertSame(3, $pivot['weight']);
        self::assertIsString($pivot['since']);
        self::assertSame('2024-01-02T04:04:05+01:00', $pivot['since']);
        $second = $linkageOnly[1] ?? null;
        self::assertIsArray($second);
        $secondMeta = $second['meta'] ?? null;
        self::assertIsArray($secondMeta);
        self::assertSame(['role' => 'mixer', 'since' => null, 'weight' => 1], $secondMeta['pivot'] ?? null);

        $albums = $this->rowsOf($this->document('/ak-albums?filter[id]=' . AkFixtures::album(1) . ',' . AkFixtures::album(2)));
        $listed = $this->rowsOf($this->document('/ak-albums?include=credited&filter[id]=' . AkFixtures::album(1) . ',' . AkFixtures::album(2)));
        foreach ([AkFixtures::album(1), AkFixtures::album(2)] as $album) {
            self::assertSame(\json_encode($this->linkage($listed[$album] ?? [], 'credited')), \json_encode($this->linkage($albums[$album] ?? [], 'credited')));
        }
    }

    #[Test]
    public function aCreateLinksByAlternateKeyAndGeneratesTheAlternateKey(): void
    {
        $response = $this->handle('/ak-albums', 'POST', ['data' => [
            'type' => 'ak-albums',
            'attributes' => ['title' => 'New'],
            'relationships' => [
                'artist' => ['data' => ['type' => 'ak-artists', 'id' => \strtoupper(AkFixtures::ADA)]],
                'features' => ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::BIX], ['type' => 'ak-artists', 'id' => AkFixtures::CY]]],
            ],
        ]]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = $this->decode($response)['data'] ?? null;
        self::assertIsArray($created);
        $id = $created['id'] ?? null;
        self::assertIsString($id);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id);

        $created = $this->data('/ak-albums/' . $id);
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::ADA], $this->linkage($created, 'artist'));
        self::assertSame($this->sorted([AkFixtures::BIX, AkFixtures::CY]), $this->sorted($this->idsOf($this->listLinkage($created, 'features'))));
        self::assertContains($id, $this->ids('/ak-albums?filter[artist]=' . AkFixtures::ADA));
    }

    #[Test]
    public function linkageNamingAPrimaryKeyAHiddenOrAMissingRowIsNotFound(): void
    {
        foreach (['1', '0190a000-0000-7000-8000-000000000999'] as $id) {
            $response = $this->handle('/ak-albums', 'POST', ['data' => [
                'type' => 'ak-albums',
                'attributes' => ['title' => 'Nope'],
                'relationships' => ['artist' => ['data' => ['type' => 'ak-artists', 'id' => $id]]],
            ]]);
            self::assertSame(404, $response->getStatusCode(), $id . ': ' . $response->getContent());

            $response = $this->handle('/ak-albums/' . AkFixtures::album(1) . '/relationships/features', 'POST', ['data' => [['type' => 'ak-artists', 'id' => $id]]]);
            self::assertSame(404, $response->getStatusCode(), $id . ': ' . $response->getContent());
        }
    }

    #[Test]
    public function aClientIdTakenOnTheAlternateKeyIsAConflict(): void
    {
        foreach ([AkFixtures::ADA, \strtoupper(AkFixtures::ADA), AkFixtures::BIX] as $id) {
            $response = $this->handle('/ak-artists', 'POST', ['data' => ['type' => 'ak-artists', 'id' => $id, 'attributes' => ['name' => 'Again']]]);
            self::assertSame(409, $response->getStatusCode(), $id . ': ' . $response->getContent());
        }

        $new = '0190a000-0000-7000-8000-000000000123';
        $response = $this->handle('/ak-artists', 'POST', ['data' => ['type' => 'ak-artists', 'id' => $new, 'attributes' => ['name' => 'Dee']]]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $attributes = $this->data('/ak-artists/' . $new)['attributes'] ?? null;
        self::assertIsArray($attributes);
        self::assertSame('Dee', $attributes['name'] ?? null);
    }

    #[Test]
    public function relationshipWritesResolveTheAlternateKey(): void
    {
        $album = '/ak-albums/' . AkFixtures::album(1);
        $response = $this->handle($album . '/relationships/artist', 'PATCH', ['data' => ['type' => 'ak-artists', 'id' => AkFixtures::CY]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::CY], $this->linkage($this->data($album), 'artist'));

        $response = $this->handle($album . '/relationships/features', 'POST', ['data' => [['type' => 'ak-artists', 'id' => \strtoupper(AkFixtures::ADA)]]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame($this->sorted([AkFixtures::ADA, AkFixtures::BIX]), $this->sorted($this->ids($album . '/relationships/features')));

        $response = $this->handle($album . '/relationships/features', 'DELETE', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::BIX]]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame([AkFixtures::ADA], $this->ids($album . '/relationships/features'));

        $second = '/ak-albums/' . AkFixtures::album(2);
        $response = $this->handle($second . '/relationships/features', 'PATCH', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::BIX]]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame([AkFixtures::BIX], $this->ids($second . '/relationships/features'));
    }

    #[Test]
    public function aMorphPairHoldingThePrimaryKeyRendersTheAlternateKey(): void
    {
        $plays = $this->rows('/ak-plays');
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::ADA], $this->linkage($plays['1'] ?? [], 'subject'));
        self::assertSame(['type' => 'ak-albums', 'id' => AkFixtures::album(2)], $this->linkage($plays['2'] ?? [], 'subject'));
        self::assertSame(['type' => 'ak-labels', 'id' => 'l1'], $this->linkage($plays['3'] ?? [], 'subject'));
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::BIX], $this->linkage($plays['5'] ?? [], 'subject'));
        self::assertNull($this->linkage($plays['6'] ?? [], 'subject'));

        self::assertSame(
            ['ak-albums:' . AkFixtures::album(2), 'ak-artists:' . AkFixtures::ADA, 'ak-artists:' . AkFixtures::BIX, 'ak-labels:l1'],
            $this->sorted($this->includedKeys($this->document('/ak-plays?include=subject&filter[id]=1,2,3,5,6'))),
        );
        self::assertSame(AkFixtures::album(2), $this->data('/ak-plays/2/subject')['id'] ?? null);

        self::assertSame(['1'], $this->ids('/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=' . AkFixtures::ADA));
        self::assertSame(['5'], $this->ids('/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=' . \strtoupper(AkFixtures::BIX)));
        self::assertSame([], $this->ids('/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=1'));
        self::assertSame(['2'], $this->ids('/ak-plays?filter[subject][type]=ak-albums&filter[subject][id]=' . AkFixtures::album(2)));
        self::assertSame(['3'], $this->ids('/ak-plays?filter[subject][type]=ak-labels&filter[subject][id]=l1'));
    }

    #[Test]
    public function aMorphPairWriteStoresThePrimaryKey(): void
    {
        $response = $this->handle('/ak-plays/6/relationships/subject', 'PATCH', ['data' => ['type' => 'ak-albums', 'id' => AkFixtures::album(1)]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame(['type' => 'ak-albums', 'id' => AkFixtures::album(1)], $this->linkage($this->data('/ak-plays/6'), 'subject'));
        $this->assertStoredPair('ak_play', 6, 'subjectId', 1, AkFixtures::album(1));
    }

    #[Test]
    public function aMorphPairStoringAlternateKeysRendersThemAsTheyAre(): void
    {
        $pins = $this->rows('/ak-pins');
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::ADA], $this->linkage($pins['1'] ?? [], 'item'));
        self::assertSame(['type' => 'ak-albums', 'id' => AkFixtures::album(2)], $this->linkage($pins['2'] ?? [], 'item'));
        self::assertSame(['type' => 'ak-labels', 'id' => 'l2'], $this->linkage($pins['3'] ?? [], 'item'));
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::BIX], $this->linkage($pins['5'] ?? [], 'item'));

        self::assertSame(['1'], $this->ids('/ak-pins?filter[item][type]=ak-artists&filter[item][id]=' . AkFixtures::ADA));
        self::assertSame(['5'], $this->ids('/ak-pins?filter[item][type]=ak-artists&filter[item][id]=' . AkFixtures::BIX));

        $response = $this->handle('/ak-pins/3/relationships/item', 'PATCH', ['data' => ['type' => 'ak-artists', 'id' => AkFixtures::CY]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::CY], $this->linkage($this->data('/ak-pins/3'), 'item'));
        $this->assertStoredPair('ak_pin', 3, 'itemId', AkFixtures::CY, AkFixtures::CY);
    }

    #[Test]
    public function anEncodedAlternateKeyDecodesToItsColumn(): void
    {
        $venue = $this->data('/ak-venues/venue-hall')['attributes'] ?? null;
        self::assertIsArray($venue);
        self::assertSame('Hall', $venue['name'] ?? null);
        self::assertSame(404, $this->handle('/ak-venues/hall')->getStatusCode());
        self::assertSame(['venue-hall'], $this->ids('/ak-venues?filter[id]=venue-hall'));
        self::assertSame(['venue-hall'], $this->ids('/ak-venues?filter[id]=venue-hall,venue-cellar&filter[notId]=venue-cellar'));
        self::assertSame(['type' => 'ak-venues', 'id' => 'venue-hall'], $this->linkage($this->data('/ak-plays/7'), 'subject'));
        self::assertSame(['type' => 'ak-venues', 'id' => 'venue-hall'], $this->linkage($this->data('/ak-pins/6'), 'item'));
        self::assertSame(['6'], $this->ids('/ak-pins?filter[item][type]=ak-venues&filter[item][id]=venue-hall'));
        self::assertSame(['7'], $this->ids('/ak-plays?filter[subject][type]=ak-venues&filter[subject][id]=venue-hall'));
    }

    #[Test]
    public function theInverseOfAStoredPairReadsByTheFormThePairHolds(): void
    {
        self::assertSame(['1'], $this->ids('/ak-artists/' . AkFixtures::ADA . '/plays'));
        self::assertSame(['7'], $this->ids('/ak-venues/venue-hall/plays'));
        self::assertSame(['1'], $this->ids('/ak-artists/' . AkFixtures::ADA . '/pins'));
        self::assertSame(['5'], $this->ids('/ak-artists/' . AkFixtures::BIX . '/pins'));
        self::assertSame(['6'], $this->ids('/ak-venues/venue-hall/pins'));
    }

    #[Test]
    public function theInverseWriteOfAStoredPairStoresTheFormItsRelationHolds(): void
    {
        $response = $this->handle('/ak-artists/' . AkFixtures::CY . '/relationships/pins', 'POST', ['data' => [['type' => 'ak-pins', 'id' => '7']]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::CY], $this->linkage($this->data('/ak-pins/7'), 'item'));
        $this->assertStoredPair('ak_pin', 7, 'itemId', AkFixtures::CY, AkFixtures::CY);

        $response = $this->handle('/ak-artists/' . AkFixtures::CY . '/relationships/plays', 'POST', ['data' => [['type' => 'ak-plays', 'id' => '6']]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::CY], $this->linkage($this->data('/ak-plays/6'), 'subject'));
        $this->assertStoredPair('ak_play', 6, 'subjectId', 4, AkFixtures::CY);
    }

    #[Test]
    public function aPairReadThroughAClosureIsTranslatedToo(): void
    {
        $plays = $this->rows('/ak-plays?filter[id]=1,2,5,6');
        foreach (['1', '2', '5', '6'] as $play) {
            self::assertSame($this->linkage($plays[$play] ?? [], 'subject'), $this->linkage($plays[$play] ?? [], 'origin'), $play);
        }

        self::assertSame(
            $this->sorted(['ak-albums:' . AkFixtures::album(1), 'ak-artists:' . AkFixtures::BIX, 'ak-artists:' . AkFixtures::HIDDEN]),
            $this->sorted($this->keysOf($this->listLinkage(['relationships' => ['queued' => ['data' => $this->document('/ak-playlists/1/relationships/queued')['data'] ?? null]]], 'queued'))),
        );
    }

    #[Test]
    public function aNumericAlternateKeyNeverMatchesAnotherRowsPrimaryKey(): void
    {
        $stations = $this->rows('/ak-stations?include=plays');
        self::assertSame(['8'], $this->idsOf($this->listLinkage($stations['2'] ?? [], 'plays')));
        self::assertSame([], $this->listLinkage($stations['1'] ?? [], 'plays'));
        self::assertSame(['8'], $this->ids('/ak-stations/2/plays'));
        self::assertSame([], $this->ids('/ak-stations/1/plays'));
        self::assertSame(['type' => 'ak-stations', 'id' => '2'], $this->linkage($this->data('/ak-plays/8'), 'subject'));
        self::assertSame(['8'], $this->ids('/ak-plays?filter[subject][type]=ak-stations&filter[subject][id]=2'));
        self::assertSame([], $this->ids('/ak-plays?filter[subject][type]=ak-stations&filter[subject][id]=1'));
    }

    #[Test]
    public function aUuidTypedAlternateKeyIsLookedUpInItsColumnsForm(): void
    {
        self::assertSame(AkFixtures::TAPE, $this->data('/ak-tapes/' . AkFixtures::TAPE)['id'] ?? null);
        self::assertSame(AkFixtures::TAPE, $this->data('/ak-tapes/' . \strtoupper(AkFixtures::TAPE))['id'] ?? null);
        self::assertSame([AkFixtures::TAPE], $this->ids('/ak-tapes?filter[id]=' . AkFixtures::TAPE));
        self::assertSame(404, $this->handle('/ak-tapes/0190c000-0000-7000-8000-000000000999')->getStatusCode());
    }

    #[Test]
    public function linkRowsHoldingPrimaryKeysRenderAndStoreThem(): void
    {
        self::assertSame(['1'], $this->ids('/ak-playlists?filter[entry][type]=ak-artists&filter[entry][id]=' . AkFixtures::BIX));
        self::assertSame(['1'], $this->ids('/ak-playlists?filter[entry][type]=ak-albums&filter[entry][id]=' . AkFixtures::album(1)));
        self::assertSame([], $this->ids('/ak-playlists?filter[entry][type]=ak-artists&filter[entry][id]=2'));

        $response = $this->handle('/ak-playlists/2/relationships/entries', 'PATCH', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::ADA], ['type' => 'ak-albums', 'id' => AkFixtures::album(3)]]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame(
            ['ak-albums:' . AkFixtures::album(3), 'ak-artists:' . AkFixtures::ADA],
            $this->sorted($this->keysOf($this->listLinkage($this->data('/ak-playlists/2'), 'entries'))),
        );
        self::assertSame(
            ['ak-albums:' . AkFixtures::album(3), 'ak-artists:' . AkFixtures::ADA],
            $this->sorted($this->includedKeys($this->document('/ak-playlists/2?include=entries'))),
        );
        $this->assertStoredEntries(2, [['ak-artists', '1', AkFixtures::ADA], ['ak-albums', '3', AkFixtures::album(3)]]);
    }

    protected static function visibleAlbums(): string
    {
        return \implode(',', \array_map(AkFixtures::album(...), [1, 2, 4, 5, 6]));
    }

    /**
     * Doctrine checks the pair's id column holds `$primaryKey`; in memory it holds the
     * rendered id, `$wireId`.
     */
    protected function assertStoredPair(string $table, int $row, string $column, int|string $primaryKey, string $wireId): void {}

    /**
     * @param list<array{string, string, string}> $entries type, primary key, wire id
     */
    protected function assertStoredEntries(int $playlist, array $entries): void {}

    /**
     * @return array<string, mixed>
     */
    protected function document(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $this->decode($response);
    }

    /**
     * @return array<string, mixed>
     */
    protected function data(string $path): array
    {
        $data = $this->document($path)['data'] ?? null;
        self::assertIsArray($data, $path);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return list<string>
     */
    protected function ids(string $path): array
    {
        $data = $this->document($path)['data'] ?? null;
        self::assertIsArray($data, $path);

        return \array_values(\array_map(static fn(mixed $row): string => \is_array($row) && \is_string($row['id'] ?? null) ? $row['id'] : '', $data));
    }

    /**
     * @return list<string>
     */
    private function sortedIds(string $path): array
    {
        return $this->sorted($this->ids($path));
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    protected function sorted(array $values): array
    {
        \sort($values);

        return $values;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function rows(string $path): array
    {
        return $this->rowsOf($this->document($path));
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, array<string, mixed>>
     */
    protected function rowsOf(array $document): array
    {
        $rows = [];
        foreach (\is_array($document['data'] ?? null) ? $document['data'] : [] as $row) {
            if (\is_array($row) && \is_string($row['id'] ?? null)) {
                $rows[$row['id']] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $resource
     */
    protected function linkage(array $resource, string $relation): mixed
    {
        $relationships = $resource['relationships'] ?? null;
        self::assertIsArray($relationships);
        $relationship = $relationships[$relation] ?? null;
        self::assertIsArray($relationship, $relation);
        self::assertArrayHasKey('data', $relationship, $relation);

        return $relationship['data'];
    }

    /**
     * @param array<string, mixed> $resource
     *
     * @return list<array<string, mixed>>
     */
    protected function listLinkage(array $resource, string $relation): array
    {
        $linkage = $this->linkage($resource, $relation);
        self::assertIsArray($linkage);

        $identifiers = [];
        foreach ($linkage as $identifier) {
            self::assertIsArray($identifier);
            $identifiers[] = \array_filter($identifier, static fn(mixed $key): bool => \is_string($key), \ARRAY_FILTER_USE_KEY);
        }

        return $identifiers;
    }

    /**
     * @param list<array<string, mixed>> $identifiers
     *
     * @return list<string>
     */
    protected function idsOf(array $identifiers): array
    {
        return \array_map(static fn(array $identifier): string => \is_string($identifier['id'] ?? null) ? $identifier['id'] : '', $identifiers);
    }

    /**
     * @param list<array<string, mixed>> $identifiers
     *
     * @return list<string>
     */
    protected function keysOf(array $identifiers): array
    {
        return \array_map(static fn(array $identifier): string => \sprintf('%s:%s', \is_string($identifier['type'] ?? null) ? $identifier['type'] : '', \is_string($identifier['id'] ?? null) ? $identifier['id'] : ''), $identifiers);
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    protected function includedKeys(array $document): array
    {
        $keys = [];
        foreach (\is_array($document['included'] ?? null) ? $document['included'] : [] as $resource) {
            if (\is_array($resource)) {
                $keys[] = \sprintf('%s:%s', \is_string($resource['type'] ?? null) ? $resource['type'] : '', \is_string($resource['id'] ?? null) ? $resource['id'] : '');
            }
        }

        return $keys;
    }
}
