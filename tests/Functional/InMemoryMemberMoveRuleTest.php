<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\MrInMemoryTestKernel;

final class InMemoryMemberMoveRuleTest extends MemberMoveRuleConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return MrInMemoryTestKernel::class;
    }

    protected function afterBoot(): void
    {
        parent::afterBoot();
        MrInMemoryTestKernel::reset();
    }
}
