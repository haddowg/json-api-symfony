<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\Doctrine;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BaseBcParentResource;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcParent;

#[AsJsonApiResource(entity: BcParent::class)]
final class BcParentResource extends BaseBcParentResource {}
