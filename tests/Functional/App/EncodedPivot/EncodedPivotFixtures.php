<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\EncodedPivot;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;

/**
 * Team 1 holds players 1 and 2, wearing shirts 7 and 9. Each record keeps its stored id and
 * each store keys it by its wire id, while the seeded pivot rows key the players by the ids
 * the records keep.
 */
final class EncodedPivotFixtures
{
    /** @var array{teams: InMemoryDataProvider, players: InMemoryDataProvider}|null */
    private ?array $stores = null;

    public function teams(): InMemoryDataProvider
    {
        return $this->stores()['teams'];
    }

    public function players(): InMemoryDataProvider
    {
        return $this->stores()['players'];
    }

    public function teamsPersister(): InMemoryDataPersister
    {
        $players = $this->players();

        return new InMemoryDataPersister(
            'enc-teams',
            $this->teams()->store(),
            static fn(): object => (object) ['id' => null, 'name' => null, 'players' => []],
            static fn(string $type, string $id): ?object => $type === 'enc-players' ? $players->store()->find($id) : null,
        );
    }

    /**
     * @return array{teams: InMemoryDataProvider, players: InMemoryDataProvider}
     */
    private function stores(): array
    {
        if ($this->stores !== null) {
            return $this->stores;
        }

        $players = ['player-1' => (object) ['id' => '1', 'name' => 'Ann'], 'player-2' => (object) ['id' => '2', 'name' => 'Bob']];
        $team = (object) ['id' => '1', 'name' => 'Reds', 'players' => \array_values($players)];

        $players = new InMemoryDataProvider('enc-players', $players, static fn(object $item): string => \is_scalar($item->id ?? null) ? 'player-' . $item->id : '');
        $teams = new InMemoryDataProvider('enc-teams', ['team-1' => $team], static fn(object $item): string => \is_scalar($item->id ?? null) ? 'team-' . $item->id : '');
        $teams->store()->writePivotRows($team, 'players', ['1' => ['shirt' => 7], '2' => ['shirt' => 9]]);

        return $this->stores = ['teams' => $teams, 'players' => $players];
    }
}
