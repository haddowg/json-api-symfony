<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Exception\DescribedErrorInterface;
use haddowg\JsonApi\Exception\ErrorDescriptor;
use haddowg\JsonApi\Exception\ErrorScope;

/**
 * What a listener answers a move of a locked member with, documented on the operations of
 * `fk-teams` that can move one.
 */
final class MemberLocked extends AbstractJsonApiException implements DescribedErrorInterface
{
    public function __construct()
    {
        parent::__construct('The member is locked and cannot change parent.', self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'MEMBER_LOCKED',
            status: 409,
            title: 'Member locked',
            scope: ErrorScope::on('fk-teams', 'update', 'updateRelationship.members', 'addRelationship.members'),
        );
    }

    public function getErrors(): array
    {
        return [self::describe()->toError(detail: $this->getMessage())];
    }
}
