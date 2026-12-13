<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use haddowg\JsonApi\OpenApi\Metadata\NoContent;
use haddowg\JsonApi\Response\NoContentResponse;
use haddowg\JsonApiBundle\Action\ActionContext;
use haddowg\JsonApiBundle\Action\ActionHandlerInterface;
use haddowg\JsonApiBundle\Attribute\AsJsonApiAction;
use haddowg\JsonApiBundle\DataPersister\DataPersisterRegistry;

/**
 * A writing action: makes the entry a side entry and queues its parent to check.
 */
#[AsJsonApiAction(type: 'bcEntries', path: 'demote', responds: [new NoContent()])]
final readonly class DemoteBcEntry implements ActionHandlerInterface
{
    public function __construct(private DataPersisterRegistry $persisters) {}

    public function handle(ActionContext $context): NoContentResponse
    {
        $entry = $context->entity();
        \assert($entry instanceof BcEntry);

        $entry->kind = 'side';
        $this->persisters->forType('bcEntries')->update('bcEntries', $entry);
        if ($entry->parent !== null) {
            $context->validateBeforeCommit($entry->parent);
        }

        return $context->noContent();
    }
}
