<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\NullSort;

/**
 * Two charts. Chart `c1` ranks songs `s1` 2 and `s3` 1 and leaves `s2` and `s4` unranked;
 * chart `c2` leaves `s5` unranked and ranks `s6` 3; song `s7` is on no chart. The entries
 * place `s1` 3rd and `s3` 1st on `c1` and leave `s2` unplaced, and leave `s5` unplaced and
 * place `s6` 2nd on `c2`.
 */
final class NsFixtures
{
    /**
     * @return array{charts: list<NsChart>, songs: list<NsSong>, entries: list<NsEntry>}
     */
    public static function graph(bool $memory = false): array
    {
        $charts = [new NsChart('c1', 'Alpha'), new NsChart('c2', 'Beta')];
        $songs = [];
        foreach ([['s1', 2, 0], ['s2', null, 0], ['s3', 1, 0], ['s4', null, 0], ['s5', null, 1], ['s6', 3, 1], ['s7', null, null]] as [$id, $rank, $chart]) {
            $songs[] = new NsSong($id, $rank, $chart === null ? null : $charts[$chart]);
        }
        if ($memory) {
            foreach ($charts as $chart) {
                $chart->songs = \array_values(\array_filter($songs, static fn(NsSong $song): bool => $song->chart === $chart));
            }
        }

        $entries = [];
        foreach ([[0, 0, 3], [0, 1, null], [0, 2, 1], [1, 4, null], [1, 5, 2]] as [$chart, $song, $position]) {
            $entries[] = new NsEntry($charts[$chart], $songs[$song], $position);
            $charts[$chart]->entries[] = $songs[$song];
        }

        return ['charts' => $charts, 'songs' => $songs, 'entries' => $entries];
    }
}
