<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\DataPersister;

use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * A persister that tells the OpenAPI document which relationship write refusals it can
 * raise for the types it serves.
 *
 * The document reads both answers only to decide which error codes a write offers. A
 * persister that doesn't implement this is taken to raise both, so its document lists
 * every code it might return.
 */
interface DeclaresWriteRefusalsInterface
{
    /**
     * Whether a write to `$relation` of `$type` can be refused for leaving a member without
     * a parent storage requires, which the document offers as `403`
     * `FULL_REPLACEMENT_PROHIBITED` and `REMOVAL_PROHIBITED`.
     */
    public function canRefuseDetachment(string $type, RelationInterface $relation): bool;

    /**
     * Whether linkage to `$relation` of `$type` can name a related resource this persister
     * answers `404` for. Linkage to a related type a provider serves is checked against
     * that provider before the write, so the document offers the `404` there whatever this
     * returns.
     */
    public function canMissLinkage(string $type, RelationInterface $relation): bool;
}
