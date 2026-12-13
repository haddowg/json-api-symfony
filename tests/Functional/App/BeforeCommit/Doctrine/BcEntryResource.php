<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\Doctrine;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BaseBcEntryResource;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcEntry;

#[AsJsonApiResource(entity: BcEntry::class)]
final class BcEntryResource extends BaseBcEntryResource {}
