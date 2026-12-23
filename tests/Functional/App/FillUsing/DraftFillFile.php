<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\FillUsing;

use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApiBundle\Action\ActionContext;
use haddowg\JsonApiBundle\Action\ActionHandlerInterface;
use haddowg\JsonApiBundle\Action\ActionInput;
use haddowg\JsonApiBundle\Action\ActionScope;
use haddowg\JsonApiBundle\Attribute\AsJsonApiAction;

/**
 * Answers with the file its input document describes, storing nothing.
 */
#[AsJsonApiAction(type: 'fill-files', path: 'draft', scope: ActionScope::Collection, input: ActionInput::Document, inputType: 'fill-files')]
final class DraftFillFile implements ActionHandlerInterface
{
    public function handle(ActionContext $context): DataResponse
    {
        $file = $context->input();
        \assert($file instanceof FillFile);
        $file->id = 99;

        return $context->data($file);
    }
}
