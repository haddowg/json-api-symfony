<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection;

use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApiBundle\Action\ActionContext;
use haddowg\JsonApiBundle\Action\ActionHandlerInterface;
use haddowg\JsonApiBundle\Action\ActionInput;
use haddowg\JsonApiBundle\Action\ActionInputFactoryInterface;
use haddowg\JsonApiBundle\Action\ActionScope;
use haddowg\JsonApiBundle\Attribute\AsJsonApiAction;

/**
 * Takes a `roNotes` document by `POST` or `PATCH` and answers with its title, storing
 * nothing.
 */
#[AsJsonApiAction(
    type: 'roNotes',
    path: 'draft',
    methods: ['POST', 'PATCH'],
    scope: ActionScope::Collection,
    input: ActionInput::Document,
    inputType: 'roNotes',
    responds: [new MetaResult()],
)]
class DraftRoNote implements ActionHandlerInterface, ActionInputFactoryInterface
{
    public function newInput(JsonApiRequestInterface $body): object
    {
        return new RoNote();
    }

    public function handle(ActionContext $context): MetaResponse
    {
        $note = $context->input();
        \assert($note instanceof RoNote);

        return $context->meta(['title' => $note->title]);
    }
}
