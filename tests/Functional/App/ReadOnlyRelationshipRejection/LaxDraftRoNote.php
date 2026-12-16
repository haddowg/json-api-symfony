<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection;

use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApiBundle\Action\ActionInput;
use haddowg\JsonApiBundle\Action\ActionScope;
use haddowg\JsonApiBundle\Attribute\AsJsonApiAction;

/**
 * {@see DraftRoNote} on the `lax` server.
 */
#[AsJsonApiAction(
    type: 'roNotes',
    path: 'draft',
    methods: ['POST', 'PATCH'],
    scope: ActionScope::Collection,
    input: ActionInput::Document,
    inputType: 'roNotes',
    responds: [new MetaResult()],
    server: 'lax',
)]
final class LaxDraftRoNote extends DraftRoNote {}
