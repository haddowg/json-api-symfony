<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

#[AsJsonApiResource(server: ['default', 'lax', 'inherits', 'both'])]
final class RoNoteResource extends BaseRoNoteResource {}
