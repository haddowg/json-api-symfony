<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Doctrine;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Tests\Functional\App\Atomic\BaseDraftResource;

/**
 * The Doctrine `drafts` resource: written by the transactional Doctrine persister, yet
 * kept out of Atomic Operations batches.
 */
#[AsJsonApiResource(entity: DraftEntity::class, atomic: false)]
final class DoctrineDraftResource extends BaseDraftResource {}
