<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;

/**
 * Note `n0` with its one log `l1`, as entities to persist and as the in-memory stores.
 */
final class ClFixtures
{
    /**
     * @var array{note: ClNote, log: ClLog}|null
     */
    private ?array $graph = null;

    /**
     * @return array{note: ClNote, log: ClLog}
     */
    public static function graph(): array
    {
        $note = new ClNote('n0', 'Seeded');
        $log = new ClLog('l1', 'Opened', $note);

        return ['note' => $note, 'log' => $log];
    }

    public function notes(): InMemoryDataProvider
    {
        return ClInMemoryTestKernel::provider('cl-notes', ['n0' => $this->linked()['note']]);
    }

    public function logs(): InMemoryDataProvider
    {
        return ClInMemoryTestKernel::provider('cl-logs', ['l1' => $this->linked()['log']]);
    }

    /**
     * @return array{note: ClNote, log: ClLog}
     */
    private function linked(): array
    {
        if ($this->graph === null) {
            $this->graph = self::graph();
            $this->graph['note']->logs = [$this->graph['log']];
        }

        return $this->graph;
    }
}
