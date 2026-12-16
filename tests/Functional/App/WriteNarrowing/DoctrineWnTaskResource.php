<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\WriteNarrowing;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

#[AsJsonApiResource(entity: WnTask::class)]
final class DoctrineWnTaskResource extends BaseWnTaskResource {}
