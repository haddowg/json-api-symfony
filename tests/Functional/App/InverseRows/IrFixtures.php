<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Symfony\Component\Uid\Uuid;

/**
 * Four playlists, the third hidden, and what they hold.
 *
 * - Track 1 is in playlists 1, 2, 3 and 4; playlist 1 holds it twice, under both of its
 *   stored types, the row with the lower id coming second.
 * - Track 2 is in the hidden playlist 3 and in 4, track 3 only in 3, track 4 in none.
 * - Episode 1's rows hold its uuid in both cases, clip 1's its key and its wire id.
 */
final class IrFixtures
{
    public const string EPISODE = '0190b6a0-7a3c-7def-8a11-c0ffee000001';

    public const string MIX = '0190b6a0-7a3c-7def-8a11-c0ffee000002';

    /**
     * @return array<string, list<object>> the objects by type, and the link rows under `rows`
     */
    public static function graph(): array
    {
        if (IrKernel::$variant === 'encoded') {
            return self::encoded();
        }

        $curators = [new IrCurator(1, 'Zadie'), new IrCurator(2, 'Ada')];
        $playlists = [new IrPlaylist(1, 'Alpha'), new IrPlaylist(2, 'Bravo'), new IrPlaylist(3, 'Covert', true), new IrPlaylist(4, 'Delta')];
        $albums = [new IrAlbum(1, 'Seen'), new IrAlbum(2, 'Unseen')];
        $tracks = [new IrTrack(1, 'One', $albums[0]), new IrTrack(2, 'Two', $albums[0]), new IrTrack(3, 'Three', $albums[1]), new IrTrack(4, 'Four', $albums[1])];
        foreach ($tracks as $track) {
            $track->album?->tracks->add($track);
        }

        $rows = [];
        $item = static function (int $id, int $playlist, string $type, string $key, int $position, ?int $curator = null, ?string $note = null) use (&$rows, $playlists, $curators): void {
            $row = new IrPlaylistItem($id, $playlists[$playlist - 1], $type, $key, $position, new \DateTimeImmutable('2026-01-0' . $position . 'T09:00:00+00:00'), $note, $curator === null ? null : $curators[$curator - 1]);
            $playlists[$playlist - 1]->items->add($row);
            $rows[] = $row;
        };
        $item(12, 1, 'song', '1', 9, 1, 'later');
        $item(11, 1, 'track', '1', 3, 2, 'first');
        $item(13, 2, 'song', '1', 1, 1, 'opener');
        $item(14, 3, 'track', '1', 5);
        $item(15, 4, 'track', '1', 2, 1);
        $item(16, 3, 'track', '2', 1);
        $item(17, 4, 'track', '2', 7, null, 'kept from its track');
        $item(18, 3, 'track', '3', 2);
        // An episode whose stored id reads like track 4's key.
        $item(19, 2, 'episode', '4', 4);
        $item(21, 1, 'episode', \strtoupper(self::EPISODE), 4);
        $item(22, 2, 'episode', self::EPISODE, 5);
        $item(23, 1, 'episode', self::EPISODE, 6);
        if (IrKernel::$variant === 'servers') {
            $item(25, 2, 'show', '1', 6);
            $item(26, 3, 'show', '1', 7);
        }
        $item(31, 1, 'mix', self::MIX, 5);
        $item(32, 3, 'mix', self::MIX, 6);
        $item(41, 1, 'clip', '1', 7);
        $item(42, 2, 'clip', 'clip-1', 8);
        $item(43, 1, 'clip', 'clip-1', 8);

        $entry = static function (int $playlist, string $kind, string $code, int $gain) use (&$rows, $playlists): void {
            $row = new IrCrateEntry($playlists[$playlist - 1], $kind, $code, $gain);
            $playlists[$playlist - 1]->samples->add($row);
            $rows[] = $row;
        };
        $entry(1, 'loop', 'kick', 1);
        $entry(1, 'sample', 'kick', 2);
        $entry(2, 'sample', 'kick', 3);
        // Sample 1's primary key, which is another sample's code.
        $entry(4, 'sample', '1', 4);

        return [
            'curators' => $curators,
            'playlists' => $playlists,
            'albums' => $albums,
            'tracks' => $tracks,
            'episodes' => [new IrEpisode(self::EPISODE, 'Pilot')],
            'mixes' => [new IrMix(Uuid::fromString(self::MIX), 'Night')],
            'clips' => [new IrClip(1, 'Teaser'), new IrClip(2, 'Trailer')],
            'samples' => [new IrSample(1, 'kick', 'Kick'), new IrSample(2, '1', 'Snare')],
            'rows' => $rows,
        ];
    }

    /**
     * Link rows storing wire ids, more than one statement can chain a condition for. Clips
     * 101 to 2100 are in Alpha by wire id. The first six are:
     *
     * - clip 1 in Alpha by wire id and in Bravo by key, 5 and 6 in Delta by wire id and key;
     * - 2 and 3 only in the hidden playlist, by wire id and by key, and 4 in none.
     *
     * Delta also holds ids that name no clip. Each playlist leads with a clip.
     *
     * @return array<string, list<object>>
     */
    private static function encoded(): array
    {
        $clips = [];
        foreach ([...\range(1, 6), ...\range(101, 2100)] as $id) {
            $clips[] = new IrClip($id, 'Clip ' . $id);
        }
        $playlists = [new IrPlaylist(1, 'Alpha', false, $clips[4]), new IrPlaylist(2, 'Bravo', false, $clips[1]), new IrPlaylist(3, 'Covert', true, $clips[5]), new IrPlaylist(4, 'Delta', false, $clips[0])];

        $rows = [];
        $item = static function (int $playlist, string $key) use (&$rows, $playlists): void {
            $row = new IrPlaylistItem(\count($rows) + 100, $playlists[$playlist - 1], 'clip', $key, 1);
            $playlists[$playlist - 1]->items->add($row);
            $rows[] = $row;
        };
        foreach ([[1, 'clip-1'], [2, '1'], [3, 'clip-2'], [3, '3'], [4, 'clip-5'], [4, '6'], [4, 'nonsense'], [4, 'clip-'], [4, 'clip-999999'], [4, '888888']] as [$playlist, $key]) {
            $item($playlist, $key);
        }
        foreach (\range(101, 2100) as $id) {
            $item(1, 'clip-' . $id);
        }

        $entries = [];
        // Kick by wire id, `ab` and solo by code, hat only where it is hidden.
        foreach ([[1, 'loop', 'kcik'], [2, 'sample', 'ab'], [3, 'sample', 'tah'], [4, 'loop', 'solo']] as [$playlist, $kind, $code]) {
            $entry = new IrCrateEntry($playlists[$playlist - 1], $kind, $code, 1);
            $playlists[$playlist - 1]->samples->add($entry);
            $entries[] = $entry;
        }

        return [
            'curators' => [],
            'clips' => $clips,
            'playlists' => $playlists,
            'albums' => [],
            'tracks' => [new IrTrack(1, 'One')],
            'episodes' => [],
            'mixes' => [],
            'samples' => [new IrSample(1, 'kick', 'Kick'), new IrSample(2, 'ab', 'Up'), new IrSample(3, 'hat', 'Hat'), new IrSample(4, 'solo', 'Solo')],
            'rows' => [...$rows, ...$entries],
        ];
    }

    public static function idOf(object $item): string
    {
        return match (true) {
            $item instanceof IrClip => (new IrClipEncoder())->encode($item->id),
            $item instanceof IrSample => IrKernel::$variant === 'encoded' ? (new IrSampleEncoder())->encode($item->code) : (string) $item->code,
            $item instanceof IrMix => $item->id->toRfc4122(),
            $item instanceof IrEpisode => $item->id,
            $item instanceof IrPlaylist, $item instanceof IrTrack, $item instanceof IrAlbum, $item instanceof IrCurator => (string) $item->id,
            default => '',
        };
    }
}
