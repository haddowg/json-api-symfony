<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataProvider;

/**
 * A provider whose types can keep their rows under a primary key that isn't their wire
 * id, because their `Id` reads an alternate key.
 *
 * A polymorphic relation that stores `[type, id]` pairs (a `MorphTo` or `MorphToMany`
 * declared with `identifiedBy()`, `identifiedByColumns()`, `identifiedByRows()` or
 * `queriedBy()`) holds each target's primary key unless it declares
 * `storesAlternateKeys()`. The bundle translates such a pair's id through this interface
 * before it renders the pair, loads its target or compares it with linkage, and
 * translates a wire id the other way before a `WhereMorph` filter or a link-row write
 * stores or compares it. A provider whose stores key rows by their wire id, such as the
 * in-memory provider, needs nothing and doesn't implement it.
 */
interface TranslatesStoredKeysInterface
{
    /**
     * Whether a stored pair naming `$type` holds a key other than its wire id: its `Id`
     * reads an alternate key.
     */
    public function translatesStoredKeys(string $type): bool;

    /**
     * The wire ids of the `$type` rows whose primary keys are `$keys`, keyed by each key
     * as a string. A key no row holds is left out. The lookup is not scoped; a scoped
     * read of the rows decides which of them the caller sees.
     *
     * @param list<string|int> $keys
     *
     * @return array<string, string>
     */
    public function wireIdsOfStoredKeys(string $type, array $keys): array;

    /**
     * The primary keys of the `$type` rows whose wire ids are `$wireIds`, keyed by each
     * wire id as sent, in the form a stored pair holds them. A wire id no row holds is
     * left out.
     *
     * @param list<string> $wireIds
     *
     * @return array<string, string|int>
     */
    public function storedKeysOfWireIds(string $type, array $wireIds): array;
}
