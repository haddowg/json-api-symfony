<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;

/**
 * The in-memory `roNotes`, seeded as {@see self::seed()} describes.
 */
final class RoFactory
{
    private static ?InMemoryDataProvider $notes = null;

    public static function createProvider(): InMemoryDataProvider
    {
        return self::notes();
    }

    public static function createPersister(): InMemoryDataPersister
    {
        $notes = self::notes();

        return new InMemoryDataPersister(
            'roNotes',
            $notes->store(),
            static fn(): RoNote => new RoNote(),
            static fn(string $type, string $id): ?object => $type === 'roNotes' ? $notes->store()->find($id) : null,
        );
    }

    public static function reset(): void
    {
        self::$notes = null;
    }

    /**
     * Notes 1 "First", 2 "Second" and 3 "Third". Note 3 is a child of note 1, and no note
     * has a partner.
     *
     * @return array<int, RoNote>
     */
    public static function seed(): array
    {
        $notes = [1 => new RoNote('First'), 2 => new RoNote('Second'), 3 => new RoNote('Third')];
        $notes[3]->parent = $notes[1];
        $notes[1]->children->add($notes[3]);

        return $notes;
    }

    private static function notes(): InMemoryDataProvider
    {
        if (self::$notes === null) {
            $items = [];
            foreach (self::seed() as $id => $note) {
                $note->id = $id;
                $items[(string) $id] = $note;
            }
            self::$notes = new InMemoryDataProvider(
                'roNotes',
                $items,
                static fn(object $item): string => (string) ($item instanceof RoNote ? $item->id : ''),
                static function (object $item, string $id): void {
                    \assert($item instanceof RoNote);
                    $item->id = (int) $id;
                },
            );
        }

        return self::$notes;
    }
}
