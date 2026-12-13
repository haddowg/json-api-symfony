<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\DataProvider\InMemorySnapshotCoordinator;

/**
 * The in-memory parents and entries, over one snapshot coordinator so a rollback restores
 * both. Seeds parents alpha (1), beta (2) and gamma (3); alpha holds main entry 1 and side
 * entry 2, beta main entry 3, and gamma none.
 */
final class BcFactory
{
    private static ?InMemorySnapshotCoordinator $coordinator = null;

    private static ?InMemoryDataProvider $parents = null;

    private static ?InMemoryDataProvider $entries = null;

    public static function parents(): InMemoryDataProvider
    {
        if (self::$parents === null) {
            $items = [];
            foreach (['alpha', 'beta', 'gamma'] as $index => $name) {
                $parent = new BcParent();
                $parent->id = $index + 1;
                $parent->name = $name;
                $items[(string) $parent->id] = $parent;
            }

            self::$parents = new InMemoryDataProvider(
                'bcParents',
                $items,
                static fn(object $item): string => (string) ($item instanceof BcParent ? $item->id : ''),
                static function (object $item, string $id): void {
                    \assert($item instanceof BcParent);
                    $item->id = (int) $id;
                },
                coordinator: self::coordinator(),
            );
        }

        return self::$parents;
    }

    public static function entries(): InMemoryDataProvider
    {
        if (self::$entries === null) {
            $items = [];
            foreach ([[1, 'main', 'a', '1'], [2, 'side', 'b', '1'], [3, 'main', 'c', '2']] as [$id, $kind, $label, $parent]) {
                $entry = new BcEntry();
                $entry->id = $id;
                $entry->kind = $kind;
                $entry->label = $label;
                $owner = self::parents()->store()->find($parent);
                \assert($owner instanceof BcParent);
                $entry->parent = $owner;
                $items[(string) $id] = $entry;
            }

            self::$entries = new InMemoryDataProvider(
                'bcEntries',
                $items,
                static fn(object $item): string => (string) ($item instanceof BcEntry ? $item->id : ''),
                static function (object $item, string $id): void {
                    \assert($item instanceof BcEntry);
                    $item->id = (int) $id;
                },
                coordinator: self::coordinator(),
            );
        }

        return self::$entries;
    }

    public static function parentsPersister(): InMemoryDataPersister
    {
        return new InMemoryDataPersister('bcParents', self::parents()->store(), static fn(): BcParent => new BcParent());
    }

    public static function entriesPersister(): InMemoryDataPersister
    {
        $parents = self::parents();

        return new InMemoryDataPersister(
            'bcEntries',
            self::entries()->store(),
            static fn(): BcEntry => new BcEntry(),
            static fn(string $type, string $id): ?object => $type === 'bcParents' ? $parents->store()->find($id) : null,
        );
    }

    public static function reset(): void
    {
        self::$coordinator = null;
        self::$parents = null;
        self::$entries = null;
    }

    private static function coordinator(): InMemorySnapshotCoordinator
    {
        return self::$coordinator ??= new InMemorySnapshotCoordinator();
    }
}
