<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;

/**
 * The seed both kernels share: six users, three teams (team 2 hidden by the scope),
 * three folders owned by users 1 to 3, and six imports.
 *
 *  - import N's creator is user N, its author user N and its watcher user N, except
 *    import 3's author, user 99, which doesn't exist;
 *  - reviewers: 1 → [2, 3], 2 → [3, 4], 3 → [5, 99], 4 → [], 5 → [1], 6 → [6, 2];
 *  - teams: 1 → 1, 2 → 2, 3 → 3, 4 → 1, 5 → 3, 6 → 2;
 *  - folders: 1 → 1, 2 → 2, 3 → 3, 4 → 1, 5 → 2, 6 → 3;
 *  - badges: import N's is user N's gold badge, and user 3 has none.
 *
 * The in-memory kernel builds its stores from it once per container, and its lookup
 * answers `null` for a row that doesn't exist, as a closure checking first would.
 */
final class ClFixtures implements ClLookup
{
    /**
     * @var array<string, InMemoryDataProvider>|null
     */
    private ?array $providers = null;

    /**
     * @return array{cl-users: list<ClUser>, cl-teams: list<ClTeam>, cl-folders: list<ClFolder>, cl-imports: list<ClImport>, cl-badges: list<ClBadge>}
     */
    public static function graph(): array
    {
        $users = [];
        foreach (\range(1, 6) as $id) {
            $users[$id] = new ClUser($id, 'User ' . $id);
        }

        $folders = [];
        foreach (\range(1, 3) as $id) {
            $folders[$id] = new ClFolder($id, 'Folder ' . $id, $id);
        }

        $reviewers = [1 => [2, 3], 2 => [3, 4], 3 => [5, 99], 4 => [], 5 => [1], 6 => [6, 2]];
        $teams = [1 => 1, 2 => 2, 3 => 3, 4 => 1, 5 => 3, 6 => 2];
        $importFolders = [1 => 1, 2 => 2, 3 => 3, 4 => 1, 5 => 2, 6 => 3];

        $imports = [];
        foreach (\range(1, 6) as $id) {
            $imports[] = $import = new ClImport(
                $id,
                'Import ' . $id,
                $users[$id],
                $id === 3 ? 99 : $id,
                $id,
                $reviewers[$id],
                $teams[$id],
                $folders[$importFolders[$id]],
            );
            $folders[$importFolders[$id]]->imports->add($import);
        }

        // Every import's creator has a gold badge, but for user 3.
        $badges = [];
        foreach ([1, 2, 4, 5, 6] as $userId) {
            $badges[] = new ClBadge($userId, 'gold', 'Gold ' . $userId);
        }

        return [
            'cl-users' => \array_values($users),
            'cl-teams' => [new ClTeam(1, 'Team 1'), new ClTeam(2, 'Team 2', hidden: true), new ClTeam(3, 'Team 3')],
            'cl-folders' => \array_values($folders),
            'cl-imports' => $imports,
            'cl-badges' => $badges,
        ];
    }

    public function user(int $id): ?object
    {
        return $this->provider('cl-users')->store()->find((string) $id);
    }

    public function team(int $id): ?object
    {
        return $this->provider('cl-teams')->store()->find((string) $id);
    }

    public function badge(int $userId, string $code): ?object
    {
        return $this->provider('cl-badges')->store()->find($userId . '-' . $code);
    }

    public function provider(string $type): InMemoryDataProvider
    {
        if ($this->providers === null) {
            $this->providers = [];
            foreach (self::graph() as $name => $items) {
                $byId = [];
                foreach ($items as $item) {
                    $byId[$item instanceof ClBadge ? $item->slug : (string) $item->id] = $item;
                }
                $this->providers[$name] = new InMemoryDataProvider($name, $byId);
            }
        }

        return $this->providers[$type];
    }
}
