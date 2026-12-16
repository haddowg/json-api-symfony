<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Event;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * Dispatched before an add or replace moves a related resource to a new parent: once
 * per {@see $member} that currently belongs to another parent ({@see $from}) or to none
 * (`null`). Fired on the relationship endpoints, for relationships set in a create or
 * update body and for each of those in an Atomic Operations batch, when the type's
 * persister reports moves
 * ({@see \haddowg\JsonApiBundle\DataPersister\ReportsMovedMembersInterface}) or the
 * relation is written through a foreign key. A subscriber that throws aborts the write
 * before the move is stored.
 *
 * {@see $fromType} is the JSON:API type of {@see $from}, which a polymorphic foreign key
 * can make another type than {@see $type}. It is `null` when no parent holds the member.
 */
final class BeforeMemberMoveEvent
{
    use ReadsWrittenMeta;

    public function __construct(
        public readonly string $type,
        public readonly JsonApiRequestInterface $request,
        public readonly object $parent,
        public readonly RelationInterface $relation,
        public readonly object $member,
        public readonly ?object $from,
        public readonly string $serverName,
        public readonly ?string $fromType = null,
    ) {}
}
