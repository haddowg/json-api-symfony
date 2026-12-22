<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Component\Uid\Uuid;

/**
 * Four artists, one of them hidden and one whose identifier is stored in capitals, whose
 * identifiers sort in another order than their primary keys; six albums over them; two
 * labels; plays and pins of each; and a playlist.
 *
 * Doctrine assigns the integer keys in the order the rows are persisted, which is the
 * order the graph lists them, so the in-memory rows carry the same keys.
 */
final class AkFixtures
{
    public const string ADA = '0190a000-0000-7000-8000-00000000000a';
    public const string BIX = '1190a000-0000-7000-8000-00000000000b';
    public const string HIDDEN = '0290a000-0000-7000-8000-0000000000ff';
    public const string CY = '0090a000-0000-7000-8000-00000000000c';
    public const string TAPE = '0190c000-0000-7000-8000-000000000001';

    public static function album(int $number): string
    {
        return \sprintf('0190b000-0000-7000-8000-%012d', $number);
    }

    /**
     * @param bool $memory whether the rows feed the in-memory stores, whose primary key is
     *                     the rendered id, so a pair holding a primary key holds that
     *
     * @return array{artists: list<AkArtist>, albums: list<AkAlbum>, labels: list<AkLabel>, plays: list<AkPlay>, pins: list<AkPin>, playlists: list<AkPlaylist>, reviews: list<AkReview>, venues: list<AkVenue>, credits: list<AkCredit>, stations: list<AkStation>, tapes: list<AkTape>}
     */
    public static function graph(bool $memory = false): array
    {
        $artists = [
            new AkArtist(self::ADA, 'Ada'),
            new AkArtist(\strtoupper(self::BIX), 'Bix'),
            new AkArtist(self::HIDDEN, 'Hidden'),
            new AkArtist(self::CY, 'Cy'),
        ];
        $labels = [new AkLabel('l1', 'One'), new AkLabel('l2', 'Two')];
        $venues = [new AkVenue('hall', 'Hall'), new AkVenue('cellar', 'Hidden')];
        // Each station's number is the other's primary key.
        $stations = [new AkStation(1, 2, 'North'), new AkStation(2, 1, 'South')];
        $tapes = [new AkTape(1, Uuid::fromString(self::TAPE), 'Demo')];

        $albums = [];
        foreach ([[0, 0], [1, 0], [2, null], [3, 1], [0, 1], [1, null]] as $index => [$artist, $label]) {
            $albums[] = new AkAlbum(self::album($index + 1), 'Album ' . ($index + 1), $artists[$artist], $label === null ? null : $labels[$label]);
        }
        // The in-memory store reads a to-many as a plain list.
        $list = static fn(array $members): iterable => $memory ? $members : new ArrayCollection($members);
        $albums[0]->features = $list([$artists[1]]);
        $albums[1]->features = $list([$artists[0], $artists[3]]);
        $albums[2]->features = $list([$artists[0], $artists[2]]);
        foreach ([3, 4, 5] as $index) {
            $albums[$index]->features = $list([]);
        }
        $credits = [
            new AkCredit($albums[0], $artists[1], 'producer', new \DateTimeImmutable('2024-01-02 03:04:05'), 3),
            new AkCredit($albums[0], $artists[3], 'mixer', null, 1),
            new AkCredit($albums[1], $artists[0], 'writer', new \DateTimeImmutable('2023-06-01 12:00:00'), 2),
        ];
        foreach ($credits as $credit) {
            $credit->album->credited[] = $credit->artist;
        }

        foreach ($artists as $index => $artist) {
            $artist->id = $index + 1;
            // Doctrine reads the inverse side from the albums.
            $artist->albums = !$memory ? [] : \array_values(\array_filter($albums, static fn(AkAlbum $album): bool => $album->artist === $artist));
        }
        foreach ($albums as $index => $album) {
            $album->id = $index + 1;
        }
        foreach ($venues as $index => $venue) {
            $venue->id = $index + 1;
        }

        // A play's pair holds the primary key, which in memory is the rendered id.
        $key = static fn(AkArtist|AkAlbum $row): string => $memory ? \strtolower($row->identifier) : (string) $row->id;
        $plays = [
            new AkPlay(1, 'ak-artists', $key($artists[0]), $albums[0]),
            new AkPlay(2, 'ak-albums', $key($albums[1]), $albums[1]),
            new AkPlay(3, 'ak-labels', 'l1', $albums[2]),
            new AkPlay(4, 'ak-artists', $key($artists[2]), $albums[3]),
            new AkPlay(5, 'ak-artists', $key($artists[1]), $albums[0]),
            new AkPlay(6),
            new AkPlay(7, 'ak-venues', $memory ? 'venue-hall' : '1'),
            // North's primary key, which is South's number.
            new AkPlay(8, 'ak-stations', $memory ? '2' : '1'),
        ];
        // A review's foreign key holds the primary key, which in memory is the Id's value.
        $owner = static fn(AkArtist $artist): int|string => $memory ? $artist->identifier : (int) $artist->id;
        $reviews = [
            new AkReview(1, 'Great', $owner($artists[0])),
            new AkReview(2, 'Fine', $owner($artists[0])),
            new AkReview(3, 'Loud', $owner($artists[1])),
            new AkReview(4, 'Unsigned'),
        ];
        $pins = [
            new AkPin(1, 'ak-artists', self::ADA),
            new AkPin(2, 'ak-albums', self::album(2)),
            new AkPin(3, 'ak-labels', 'l2'),
            new AkPin(4, 'ak-artists', self::HIDDEN),
            new AkPin(5, 'ak-artists', \strtoupper(self::BIX)),
            // The decoded alternate key, as the venue's encoder decodes its wire id.
            new AkPin(6, 'ak-venues', 'hall'),
            new AkPin(7, 'ak-venues', 'cellar'),
        ];

        $playlist = new AkPlaylist(1, 'Mix');
        foreach ([['ak-artists', $key($artists[1])], ['ak-albums', $key($albums[0])], ['ak-artists', $key($artists[2])]] as $index => [$type, $id]) {
            $entry = new AkPlaylistEntry($playlist, $type, $id);
            if ($memory) {
                $entry->id = $index + 1;
            }
            $playlist->entries->add($entry);
        }

        return ['artists' => $artists, 'albums' => $albums, 'labels' => $labels, 'plays' => $plays, 'pins' => $pins, 'playlists' => [$playlist, new AkPlaylist(2, 'Empty')], 'reviews' => $reviews, 'venues' => $venues, 'credits' => $credits, 'stations' => $stations, 'tapes' => $tapes];
    }
}
