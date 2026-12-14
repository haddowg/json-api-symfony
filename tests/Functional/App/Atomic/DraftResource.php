<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Atomic;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * The in-memory `drafts` resource, kept out of Atomic Operations batches.
 */
#[AsJsonApiResource(atomic: false)]
final class DraftResource extends BaseDraftResource {}
