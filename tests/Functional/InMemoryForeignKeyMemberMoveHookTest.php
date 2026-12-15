<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\MemberMove\MemberMoveInMemoryTestKernel;

final class InMemoryForeignKeyMemberMoveHookTest extends ForeignKeyMemberMoveHookConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return MemberMoveInMemoryTestKernel::class;
    }

    protected function afterBoot(): void
    {
        parent::afterBoot();
        MemberMoveInMemoryTestKernel::reset();
    }
}
