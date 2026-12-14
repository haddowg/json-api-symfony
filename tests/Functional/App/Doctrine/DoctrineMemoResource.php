<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Doctrine;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Tests\Functional\App\Atomic\BaseMemoResource;

/**
 * The Doctrine `memos` resource.
 */
#[AsJsonApiResource(entity: MemoEntity::class)]
final class DoctrineMemoResource extends BaseMemoResource {}
