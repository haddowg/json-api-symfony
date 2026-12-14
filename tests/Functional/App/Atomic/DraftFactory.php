<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Atomic;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;

/**
 * Builds the in-memory `drafts` pair, an empty provider and a transactional persister over
 * the same store, and the `memos` pair whose persister links a memo to a draft.
 */
final class DraftFactory
{
    public static function createProvider(): InMemoryDataProvider
    {
        return new InMemoryDataProvider(
            'drafts',
            [],
            static function (object $item): string {
                \assert($item instanceof Draft);

                return $item->id === null ? '' : (string) $item->id;
            },
            static function (object $item, string $id): void {
                \assert($item instanceof Draft);

                $item->id = (int) $id;
            },
        );
    }

    public static function createPersister(InMemoryDataProvider $provider): InMemoryDataPersister
    {
        return new InMemoryDataPersister('drafts', $provider->store(), static fn(): Draft => new Draft());
    }

    public static function createMemoProvider(): InMemoryDataProvider
    {
        return new InMemoryDataProvider(
            'memos',
            [],
            static function (object $item): string {
                \assert($item instanceof Memo);

                return $item->id === null ? '' : (string) $item->id;
            },
            static function (object $item, string $id): void {
                \assert($item instanceof Memo);

                $item->id = (int) $id;
            },
        );
    }

    public static function createMemoPersister(InMemoryDataProvider $memos, InMemoryDataProvider $drafts): InMemoryDataPersister
    {
        return new InMemoryDataPersister(
            'memos',
            $memos->store(),
            static fn(): Memo => new Memo(),
            static fn(string $type, string $id): ?object => $type === 'drafts' ? $drafts->store()->find($id) : null,
        );
    }
}
