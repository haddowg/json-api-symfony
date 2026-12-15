<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection\Doctrine;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection\BaseRoNoteResource;
use haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection\RoNote;

#[AsJsonApiResource(entity: RoNote::class, server: ['default', 'lax', 'inherits', 'both'])]
final class RoNoteResource extends BaseRoNoteResource {}
