<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\WriteNarrowing;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\DataProvider\InMemorySnapshotCoordinator;

/**
 * The seed both kernels share. Task 1 stores a value outside every update narrowing;
 * tasks 2 and 3 are its watchers.
 */
final class WnFixtures
{
    private ?InMemoryDataProvider $provider = null;

    /**
     * @return list<WnTask>
     */
    public static function tasks(): array
    {
        $task = new WnTask();
        $task->state = WnState::Completed;
        $task->label = 'Nightly export';
        $task->priority = 9;
        $task->ceiling = 3;
        $task->note = '';
        $task->code = 'LEGACY-01';
        $task->reason = 'n/a';
        $task->slug = 'gamma';
        $task->tags = ['one', 'two', 'three'];
        $task->window = ['mode' => 'legacy', 'size' => 3];
        $task->step = ['kind' => 'wait', 'seconds' => 600];
        $task->contact = ['phone' => '555 0100'];

        $second = new WnTask();
        $third = new WnTask();
        $task->watchers->add($second);
        $task->watchers->add($third);

        return [$task, $second, $third];
    }

    public function provider(): InMemoryDataProvider
    {
        if ($this->provider === null) {
            $byId = [];
            foreach (self::tasks() as $index => $task) {
                $task->id = $index + 1;
                $byId[(string) $task->id] = $task;
            }

            $this->provider = new InMemoryDataProvider(
                'wn-tasks',
                $byId,
                static fn(object $item): string => $item instanceof WnTask && $item->id !== null ? (string) $item->id : '',
                static function (object $item, string $id): void {
                    \assert($item instanceof WnTask);
                    $item->id = (int) $id;
                },
                coordinator: new InMemorySnapshotCoordinator(),
            );
        }

        return $this->provider;
    }

    public function persister(): InMemoryDataPersister
    {
        return new InMemoryDataPersister(
            'wn-tasks',
            $this->provider()->store(),
            static fn(): WnTask => new WnTask(),
            fn(string $type, string $id): ?object => $this->provider()->store()->find($id),
        );
    }
}
