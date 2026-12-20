<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use Doctrine\Common\Collections\ArrayCollection;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;

/**
 * Note `n0` with its one log `l1`, which it also marks, the two singletons' rows and memo
 * `m1`, as entities to persist and as the in-memory stores.
 */
final class ClFixtures
{
    /**
     * @var array{note: ClNote, log: ClLog, lobby: ClLobby, desk: ClDesk, memo: ClMemo}|null
     */
    private ?array $graph = null;

    /**
     * @return array{note: ClNote, log: ClLog, lobby: ClLobby, desk: ClDesk, memo: ClMemo}
     */
    public static function graph(): array
    {
        $note = new ClNote('n0', 'Seeded');
        $log = new ClLog('l1', 'Opened', $note);
        $note->marks = new ArrayCollection([$log]);

        return ['note' => $note, 'log' => $log, 'lobby' => new ClLobby('1', 'Lobby'), 'desk' => new ClDesk('1', 'Desk'), 'memo' => new ClMemo('m1', 'Memo')];
    }

    public function notes(): InMemoryDataProvider
    {
        return ClInMemoryTestKernel::provider('cl-notes', ['n0' => $this->linked()['note']]);
    }

    public function lobbies(): InMemoryDataProvider
    {
        return ClInMemoryTestKernel::provider('cl-lobbies', ['1' => $this->linked()['lobby']]);
    }

    public function desks(): InMemoryDataProvider
    {
        return ClInMemoryTestKernel::provider('cl-desks', ['1' => $this->linked()['desk']]);
    }

    public function memos(): InMemoryDataProvider
    {
        return ClInMemoryTestKernel::provider('cl-memos', ['m1' => $this->linked()['memo']]);
    }

    public function logs(): InMemoryDataProvider
    {
        return ClInMemoryTestKernel::provider('cl-logs', ['l1' => $this->linked()['log']]);
    }

    /**
     * @return array{note: ClNote, log: ClLog, lobby: ClLobby, desk: ClDesk, memo: ClMemo}
     */
    private function linked(): array
    {
        if ($this->graph === null) {
            $this->graph = self::graph();
            $this->graph['note']->logs = [$this->graph['log']];
            $this->graph['note']->marks = [$this->graph['log']];
        }

        return $this->graph;
    }
}
