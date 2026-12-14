<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany;

class HookedRowsMtmDoctrineTestKernel extends MtmDoctrineTestKernel
{
    protected function name(): string
    {
        return 'hooked-rows-morph-many-doctrine';
    }

    protected function userResource(): string
    {
        return HookedRowsMtmUserResource::class;
    }

    protected function advertiserResource(): string
    {
        return NamingMtmAdvertiserResource::class;
    }
}
