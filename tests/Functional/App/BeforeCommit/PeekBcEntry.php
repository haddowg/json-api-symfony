<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use haddowg\JsonApi\OpenApi\Metadata\NoContent;
use haddowg\JsonApi\Response\NoContentResponse;
use haddowg\JsonApiBundle\Action\ActionContext;
use haddowg\JsonApiBundle\Action\ActionHandlerInterface;
use haddowg\JsonApiBundle\Attribute\AsJsonApiAction;

/**
 * A `GET` action, which runs without a transaction, queueing the entry's parent.
 */
#[AsJsonApiAction(type: 'bcEntries', path: 'peek', methods: ['GET'], responds: [new NoContent()])]
final readonly class PeekBcEntry implements ActionHandlerInterface
{
    public function handle(ActionContext $context): NoContentResponse
    {
        $entry = $context->entity();
        \assert($entry instanceof BcEntry);
        if ($entry->parent !== null) {
            $context->validateBeforeCommit($entry->parent);
        }

        return $context->noContent();
    }
}
