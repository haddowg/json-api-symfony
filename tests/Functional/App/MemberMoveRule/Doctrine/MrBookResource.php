<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\Doctrine;

use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\BaseMrBookResource;
use haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\MrBook;

#[AsJsonApiResource(entity: MrBook::class)]
final class MrBookResource extends BaseMrBookResource {}
