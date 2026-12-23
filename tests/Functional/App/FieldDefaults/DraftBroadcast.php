<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\FieldDefaults;

use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApiBundle\Action\ActionContext;
use haddowg\JsonApiBundle\Action\ActionHandlerInterface;
use haddowg\JsonApiBundle\Action\ActionInput;
use haddowg\JsonApiBundle\Action\ActionScope;
use haddowg\JsonApiBundle\Attribute\AsJsonApiAction;

/**
 * Answers with what its `broadcasts` input holds, without storing it.
 */
#[AsJsonApiAction(
    type: 'broadcasts',
    path: 'draft',
    methods: ['POST', 'PATCH'],
    scope: ActionScope::Collection,
    input: ActionInput::Document,
    inputType: 'broadcasts',
    responds: [new MetaResult()],
)]
final class DraftBroadcast implements ActionHandlerInterface
{
    public function handle(ActionContext $context): MetaResponse
    {
        $broadcast = $context->input();
        \assert($broadcast instanceof Broadcast);

        return $context->meta([
            'public' => $broadcast->public,
            'opensOn' => $broadcast->opens_on?->format('Y-m-d'),
        ]);
    }
}
