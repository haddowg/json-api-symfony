<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\DoctrineJsonApiTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\PlaylistTrackEntity;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The WRITABLE `belongsToMany` pivot suite (Doctrine only): the `playlists.tracks`
 * relation declares a WRITABLE `position` (an `Integer` pivot field with `min(1)`)
 * and a server-owned readOnly `addedAt` (a `DateTime`), both on the auto-detected
 * {@see \haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\PlaylistTrackEntity}
 * association entity.
 *
 * It proves the association-entity diff: adding a member with pivot meta creates the
 * join row with the value; a full replacement REORDERS the existing rows in place
 * (dropping removed members, creating added ones) and reads back the new positions;
 * a pivot value violating a constraint is a `422` pointed at the linkage meta with NO
 * write; a readOnly `addedAt` supplied in meta is ignored (server-set); a required
 * writable pivot field absent on a freshly-created row is a `422`; and the SAME
 * write convention runs inline in a whole-resource write.
 */
final class DoctrinePivotWriteTest extends JsonApiFunctionalTestCase
{
    use SeedsDoctrinePivot;

    private const string BASE_URI = 'https://example.test';

    protected static function getKernelClass(): string
    {
        return DoctrineJsonApiTestKernel::class;
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function addingAMemberWithPivotMetaCreatesTheAssociationRowWithTheValue(): void
    {
        // Playlist 2 starts with just Intro@1. Add Bridge (id 3) at position 5 via the
        // relationship endpoint — a new association row is created with that position.
        $response = $this->handle(
            self::BASE_URI . '/playlists/2/relationships/tracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '3', 'meta' => ['pivot' => ['position' => 5]]]]],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        // Read the related collection back: Bridge now a member at pivot position 5.
        $document = $this->fetchDocument('/playlists/2/tracks?sort=position');
        $byId = $this->byId($document);
        self::assertArrayHasKey('3', $byId);
        self::assertSame(5, $this->pivotField($byId['3'] ?? [], 'position'));
        // The pre-existing Intro row is untouched.
        self::assertSame(1, $this->pivotField($byId['1'] ?? [], 'position'));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aFullReplacementReordersExistingRowsAndSyncsMembership(): void
    {
        // Playlist 1 has Intro@1, Outro@2, Bridge@3. Replace with: Intro@3, Bridge@1
        // (existing rows updated IN PLACE), and DROP Outro (not in the incoming set).
        $response = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'PATCH',
            ['data' => [
                ['type' => 'tracks', 'id' => '3', 'meta' => ['pivot' => ['position' => 1]]],
                ['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => 3]]],
            ]],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $document = $this->fetchDocument('/playlists/1/tracks?sort=position');

        // Membership is exactly the incoming set (Outro dropped), ordered by the new
        // positions: Bridge(3)@1 then Intro(1)@3.
        self::assertSame(['3', '1'], $this->ids($document));

        $byId = $this->byId($document);
        self::assertSame(1, $this->pivotField($byId['3'] ?? [], 'position'));
        self::assertSame(3, $this->pivotField($byId['1'] ?? [], 'position'));
        self::assertArrayNotHasKey('2', $byId, 'Outro should have been removed');
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aReorderUpdatesTheExistingRowInPlaceNotByDeleteAndRecreate(): void
    {
        // Move Intro from position 1 to position 9 via add (upsert) — the existing
        // row is updated in place, so the server-set addedAt is preserved (not reset
        // to a new PrePersist timestamp).
        $before = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        $introAddedAt = $this->pivotField($before['1'] ?? [], 'addedAt');
        self::assertSame('2024-01-01T00:00:00+00:00', $introAddedAt);

        $response = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => 9]]]]],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $after = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        self::assertSame(9, $this->pivotField($after['1'] ?? [], 'position'));
        // The original addedAt survives — the row was updated, not recreated.
        self::assertSame('2024-01-01T00:00:00+00:00', $this->pivotField($after['1'] ?? [], 'addedAt'));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function addingAMemberAlreadyPresentUpdatesOnlyTheWritablePivotFieldsItSends(): void
    {
        $before = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        self::assertSame(1, $this->pivotField($before['1'] ?? [], 'position'));
        self::assertSame(100, $this->pivotField($before['1'] ?? [], 'weight'));
        self::assertSame('2024-01-01T00:00:00+00:00', $this->pivotField($before['1'] ?? [], 'addedAt'));

        $response = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['weight' => 50, 'addedAt' => '1999-12-31T00:00:00+00:00']]]]],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        // Intro keeps the position it didn't send and its read-only addedAt, and Outro's
        // row is untouched.
        $after = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        self::assertSame(['1', '2', '3'], \array_map(strval(...), \array_keys($after)));
        self::assertSame(1, $this->pivotField($after['1'] ?? [], 'position'));
        self::assertSame(50, $this->pivotField($after['1'] ?? [], 'weight'));
        self::assertSame('2024-01-01T00:00:00+00:00', $this->pivotField($after['1'] ?? [], 'addedAt'));
        self::assertSame($before['2'] ?? null, $after['2'] ?? null);
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aPivotValueViolatingAConstraintIs422WithNoWrite(): void
    {
        // position 0 violates min(1): a 422 pointed at the linkage meta, and no write
        // (the membership and positions are unchanged afterwards).
        $response = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'PATCH',
            ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => 0]]]]],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/data/0/meta/pivot/position', $this->firstErrorPointer($response));

        // The store is unchanged: playlist 1 still has its three members at 1, 2, 3.
        $document = $this->fetchDocument('/playlists/1/tracks?sort=position');
        self::assertSame(['1', '2', '3'], $this->ids($document));
        $byId = $this->byId($document);
        self::assertSame(1, $this->pivotField($byId['1'] ?? [], 'position'));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function anUndeclaredPivotMemberIs422(): void
    {
        $response = $this->handle(
            self::BASE_URI . '/playlists/2/relationships/tracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '3', 'meta' => ['pivot' => ['position' => 5, 'colour' => 'red']]]]],
        );
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/data/0/meta/pivot/colour', $this->firstErrorPointer($response));
        self::assertArrayNotHasKey('3', $this->byId($this->fetchDocument('/playlists/2/tracks')));

        $whole = $this->handle(self::BASE_URI . '/playlists/2', 'PATCH', ['data' => [
            'type' => 'playlists',
            'id' => '2',
            'relationships' => ['tracks' => ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => 1, 'colour' => 'red']]]]]],
        ]]);
        self::assertSame(422, $whole->getStatusCode(), (string) $whole->getContent());
        self::assertSame('/data/relationships/tracks/data/0/meta/pivot/colour', $this->firstErrorPointer($whole));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function anOpenPivotHandsItsUndeclaredMembersToItsEntry(): void
    {
        $response = $this->handle(
            self::BASE_URI . '/playlists/2/relationships/orderedTracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '3', 'meta' => ['pivot' => ['position' => 5, 'floor' => 3.0]]]]],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $this->entityManager()->clear();
        $row = $this->entityManager()->getRepository(PlaylistTrackEntity::class)->findOneBy(['playlist' => 2, 'track' => 3]);
        self::assertInstanceOf(PlaylistTrackEntity::class, $row);
        self::assertSame(['floor' => 3], $row->tempo, 'the members are normalised and handed to the entry\'s fillUsing()');

        $wrong = $this->handle(
            self::BASE_URI . '/playlists/2/relationships/orderedTracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '2', 'meta' => ['pivot' => ['position' => 6, 'floor' => 'third']]]]],
        );
        self::assertSame(422, $wrong->getStatusCode(), (string) $wrong->getContent());
        self::assertSame('/data/0/meta/pivot/floor', $this->firstErrorPointer($wrong));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aPivotValueOfTheWrongJsonTypeIs422WithNoWrite(): void
    {
        // "5" is a string, not the integer `position` takes: one 422 at the linkage meta,
        // never cast to 5.
        $response = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'PATCH',
            ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => '5']]]]],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $document = \json_decode((string) $response->getContent(), true);
        self::assertIsArray($document);
        self::assertCount(1, \is_array($document['errors'] ?? null) ? $document['errors'] : []);
        self::assertSame('/data/0/meta/pivot/position', $this->firstErrorPointer($response));

        $byId = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        self::assertSame(1, $this->pivotField($byId['1'] ?? [], 'position'));
    }

    #[Test]
    #[Group('spec:creating-resources')]
    public function anEmbeddedPivotValueOfTheWrongJsonTypeIs422(): void
    {
        $response = $this->handle(
            self::BASE_URI . '/playlists',
            'POST',
            ['data' => [
                'type' => 'playlists',
                'attributes' => ['name' => 'Fresh'],
                'relationships' => [
                    'tracks' => ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => true]]]]],
                ],
            ]],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/data/relationships/tracks/data/0/meta/pivot/position', $this->firstErrorPointer($response));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aUnionPivotValueMeetsItsMembersRules(): void
    {
        // `tempoTracks.tempo` takes a string of at most five characters or a number of
        // at least 1.
        foreach (['much too long', 0] as $tempo) {
            $response = $this->handle(
                self::BASE_URI . '/playlists/1/relationships/tempoTracks',
                'PATCH',
                ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => 1, 'tempo' => $tempo]]]]],
            );

            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertSame('/data/0/meta/pivot/tempo', $this->firstErrorPointer($response));
        }

        $response = $this->handle(
            self::BASE_URI . '/playlists',
            'POST',
            ['data' => [
                'type' => 'playlists',
                'attributes' => ['name' => 'Fresh'],
                'relationships' => [
                    'tempoTracks' => ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => 1, 'tempo' => 'much too long']]]]],
                ],
            ]],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/data/relationships/tempoTracks/data/0/meta/pivot/tempo', $this->firstErrorPointer($response));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aUnionPivotValueIsStoredByItsMember(): void
    {
        $response = $this->handle(
            self::BASE_URI . '/playlists/2/relationships/tempoTracks',
            'POST',
            ['data' => [
                ['type' => 'tracks', 'id' => '2', 'meta' => ['pivot' => ['position' => 2, 'tempo' => 'fast', 'cueOn' => '2026-04-05']]],
                ['type' => 'tracks', 'id' => '3', 'meta' => ['pivot' => ['position' => 3, 'tempo' => 120, 'cueOn' => true]]],
            ]],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $this->entityManager()->clear();
        $byId = $this->byId($this->fetchDocument('/playlists/2/relationships/tempoTracks'));
        self::assertSame('fast', $this->pivotField($byId['2'] ?? [], 'tempo'));
        self::assertSame(120, $this->pivotField($byId['3'] ?? [], 'tempo'));
        self::assertSame('2026-04-05', $this->pivotField($byId['2'] ?? [], 'cueOn'));
        self::assertTrue($this->pivotField($byId['3'] ?? [], 'cueOn'));

        // The json column holds the date member's stored form, a date string.
        $row = $this->entityManager()->getRepository(PlaylistTrackEntity::class)->findOneBy(['playlist' => 2, 'track' => 2]);
        self::assertInstanceOf(PlaylistTrackEntity::class, $row);
        self::assertSame('2026-04-05', $row->cueOn);
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aReadOnlyPivotFieldSuppliedInMetaIsIgnored(): void
    {
        // addedAt is a readOnly pivot field: supplying it in meta is ignored (never
        // written — the row keeps its server-set value), while the writable position
        // is applied. A new Bridge row on playlist 2 takes the server addedAt default,
        // not the supplied one.
        $response = $this->handle(
            self::BASE_URI . '/playlists/2/relationships/tracks',
            'POST',
            ['data' => [[
                'type' => 'tracks',
                'id' => '3',
                'meta' => ['pivot' => ['position' => 4, 'addedAt' => '1999-12-31T00:00:00+00:00']],
            ]]],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $byId = $this->byId($this->fetchDocument('/playlists/2/tracks?sort=position'));
        self::assertSame(4, $this->pivotField($byId['3'] ?? [], 'position'));
        // The supplied addedAt was ignored; the server PrePersist default stands.
        self::assertSame('2025-01-01T00:00:00+00:00', $this->pivotField($byId['3'] ?? [], 'addedAt'));
        self::assertNotSame('1999-12-31T00:00:00+00:00', $this->pivotField($byId['3'] ?? [], 'addedAt'));
    }

    #[Test]
    #[Group('spec:creating-resources')]
    public function aRequiredWritablePivotFieldAbsentOnANewRowIs422(): void
    {
        // A whole-resource CREATE (create context) of a playlist whose inline tracks
        // linkage omits the required `position` for a new row → 422 at the linkage meta.
        $response = $this->handle(
            self::BASE_URI . '/playlists',
            'POST',
            ['data' => [
                'type' => 'playlists',
                'attributes' => ['name' => 'Fresh'],
                'relationships' => [
                    'tracks' => ['data' => [['type' => 'tracks', 'id' => '1']]],
                ],
            ]],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/data/relationships/tracks/data/0/meta/pivot/position', $this->firstErrorPointer($response));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aRequiredWritablePivotFieldAbsentOnANewRelationshipEndpointRowIs422(): void
    {
        // A relationship-endpoint POST (Mode::Add) adding Bridge (id 3) to playlist 2
        // with NO meta CREATES a new association row, so the required `position` must be
        // present: a 422 at the linkage meta, before persist (never a DB NOT-NULL 500).
        $response = $this->handle(
            self::BASE_URI . '/playlists/2/relationships/tracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '3']]],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/data/0/meta/pivot/position', $this->firstErrorPointer($response));

        // No write: playlist 2 still has only its pre-existing Intro member.
        self::assertSame(['1'], $this->ids($this->fetchDocument('/playlists/2/tracks?sort=position')));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aRequiredWritablePivotFieldAbsentOnAWholeResourcePatchNewRowIs422(): void
    {
        // A whole-resource PATCH replacing playlist 2's tracks with a NEW member (Bridge,
        // id 3) carrying no meta CREATES a new association row — so the required
        // `position` must be present even though the resource operation is an update:
        // a 422 at the linkage meta, before persist (never a DB NOT-NULL 500).
        $response = $this->handle(
            self::BASE_URI . '/playlists/2',
            'PATCH',
            ['data' => [
                'type' => 'playlists',
                'id' => '2',
                'relationships' => [
                    'tracks' => ['data' => [
                        ['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => 1]]],
                        ['type' => 'tracks', 'id' => '3'],
                    ]],
                ],
            ]],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('/data/relationships/tracks/data/1/meta/pivot/position', $this->firstErrorPointer($response));

        // No write: playlist 2 still has only its pre-existing Intro member at position 1.
        $document = $this->fetchDocument('/playlists/2/tracks?sort=position');
        self::assertSame(['1'], $this->ids($document));
        $byId = $this->byId($document);
        self::assertSame(1, $this->pivotField($byId['1'] ?? [], 'position'));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function anExistingMemberPivotUpdateOmittingTheRequiredFieldKeepsItAnd200s(): void
    {
        // Intro (id 1) is already a member of playlist 1 at position 1. A relationship
        // POST (Mode::Add) re-asserting it with NO meta is a partial pivot update of an
        // EXISTING row, so the required `position` is taken from the MERGED pivot (the
        // stored value folded in) — NOT a 422 as the always-create band-aid would have
        // raised. The stored position is preserved (the persister leaves an absent
        // writable field untouched).
        $response = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '1']]],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $byId = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        // Intro keeps its stored position 1 — the merge folded it in, the persister
        // preserved it (the membership and the other members are untouched).
        self::assertSame(1, $this->pivotField($byId['1'] ?? [], 'position'));
        self::assertSame(['1', '2', '3'], $this->ids($this->fetchDocument('/playlists/1/tracks?sort=position')));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aWholeResourcePatchExistingMemberOmittingTheRequiredPivotFieldKeepsItAnd200s(): void
    {
        // A whole-resource PATCH (Mode::Replace) re-asserting playlist 1's three EXISTING
        // members with NO meta on any of them. Each is an existing row, so the required
        // `position` resolves from the merged pivot — a 200, not the band-aid's 422 — and
        // every stored position is preserved (the persister leaves them in place).
        $response = $this->handle(
            self::BASE_URI . '/playlists/1',
            'PATCH',
            ['data' => [
                'type' => 'playlists',
                'id' => '1',
                'relationships' => [
                    'tracks' => ['data' => [
                        ['type' => 'tracks', 'id' => '1'],
                        ['type' => 'tracks', 'id' => '2'],
                        ['type' => 'tracks', 'id' => '3'],
                    ]],
                ],
            ]],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $byId = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        self::assertSame(1, $this->pivotField($byId['1'] ?? [], 'position'));
        self::assertSame(2, $this->pivotField($byId['2'] ?? [], 'position'));
        self::assertSame(3, $this->pivotField($byId['3'] ?? [], 'position'));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function aCrossPivotFieldRuleIsEvaluatedAgainstTheMergedPivot(): void
    {
        // `weight >= position` is a cross-pivot-field rule. Intro (id 1) is stored at
        // position 1 (weight 100). A partial pivot update sends weight 0 and OMITS
        // position: the rule must compare the incoming weight against the MERGED (stored)
        // position — 0 >= 1 is false → 422 at the linkage meta. (Were the stored position
        // not folded in, the comparison would skip for want of a sibling and 200.)
        $violation = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['weight' => 0]]]]],
        );

        self::assertSame(422, $violation->getStatusCode(), (string) $violation->getContent());
        self::assertSame('/data/0/meta/pivot/weight', $this->firstErrorPointer($violation));

        // The store is unchanged — no write on a 422.
        $byId = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        self::assertSame(1, $this->pivotField($byId['1'] ?? [], 'position'));

        // A weight at/above the merged stored position passes (50 >= 1) and writes.
        $ok = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'POST',
            ['data' => [['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['weight' => 50]]]]],
        );

        self::assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
        $byId = $this->byId($this->fetchDocument('/playlists/1/tracks?sort=position'));
        self::assertSame(50, $this->pivotField($byId['1'] ?? [], 'weight'));
        // Position is preserved (it was omitted from the partial meta).
        self::assertSame(1, $this->pivotField($byId['1'] ?? [], 'position'));
    }

    #[Test]
    #[Group('spec:creating-resources')]
    public function aWholeResourceWriteAppliesPivotMetaInline(): void
    {
        // The SAME meta write convention inline in a whole-resource create: a new
        // playlist with two tracks at explicit positions. The 201 resource is created
        // and the related collection reads back the pivot positions.
        $response = $this->handle(
            self::BASE_URI . '/playlists',
            'POST',
            ['data' => [
                'type' => 'playlists',
                'attributes' => ['name' => 'Inline'],
                'relationships' => [
                    'tracks' => ['data' => [
                        ['type' => 'tracks', 'id' => '2', 'meta' => ['pivot' => ['position' => 1]]],
                        ['type' => 'tracks', 'id' => '1', 'meta' => ['pivot' => ['position' => 2]]],
                    ]],
                ],
            ]],
        );

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = $this->decode($response);
        $id = $this->createdId($created);

        $byId = $this->byId($this->fetchDocument('/playlists/' . $id . '/tracks?sort=position'));
        self::assertSame(1, $this->pivotField($byId['2'] ?? [], 'position'));
        self::assertSame(2, $this->pivotField($byId['1'] ?? [], 'position'));
        // The server-owned addedAt is set on each new row.
        self::assertSame('2025-01-01T00:00:00+00:00', $this->pivotField($byId['2'] ?? [], 'addedAt'));
    }

    #[Test]
    #[Group('spec:updating-relationships')]
    public function removingAMemberDropsItsAssociationRow(): void
    {
        // DELETE carries no pivot — it removes the incoming members' rows. Drop Outro
        // (id 2) from playlist 1; Intro and Bridge remain.
        $response = $this->handle(
            self::BASE_URI . '/playlists/1/relationships/tracks',
            'DELETE',
            ['data' => [['type' => 'tracks', 'id' => '2']]],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $document = $this->fetchDocument('/playlists/1/tracks?sort=position');
        self::assertSame(['1', '3'], $this->ids($document));
    }

    // --- helpers ---------------------------------------------------------------

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchDocument(string $path): array
    {
        $response = $this->handle(self::BASE_URI . $path);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->decode($response);
    }

    private function firstErrorPointer(\Symfony\Component\HttpFoundation\Response $response): ?string
    {
        $document = $this->decode($response);
        $errors = $document['errors'] ?? null;
        if (!\is_array($errors) || $errors === []) {
            return null;
        }
        $first = $errors[0] ?? null;
        if (!\is_array($first)) {
            return null;
        }
        $source = $first['source'] ?? null;
        if (!\is_array($source)) {
            return null;
        }
        $pointer = $source['pointer'] ?? null;

        return \is_string($pointer) ? $pointer : null;
    }

    /**
     * @param array<string, mixed> $document
     */
    private function createdId(array $document): string
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);
        $id = $data['id'] ?? null;
        self::assertIsString($id);

        return $id;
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

        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            $id = $resource['id'] ?? null;
            self::assertIsString($id);
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $resource
     */
    private function pivotField(array $resource, string $field): mixed
    {
        $meta = $resource['meta'] ?? null;
        if (!\is_array($meta)) {
            return null;
        }

        $pivot = $meta['pivot'] ?? null;
        if (!\is_array($pivot)) {
            return null;
        }

        return $pivot[$field] ?? null;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, array<string, mixed>>
     */
    private function byId(array $document): array
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);

        $byId = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            $id = $resource['id'] ?? null;
            self::assertIsString($id);
            /** @var array<string, mixed> $resource */
            $byId[$id] = $resource;
        }

        return $byId;
    }
}
