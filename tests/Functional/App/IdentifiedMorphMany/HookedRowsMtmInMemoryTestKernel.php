<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

class HookedRowsMtmInMemoryTestKernel extends MtmInMemoryTestKernel
{
    protected function name(): string
    {
        return 'hooked-rows-morph-many-inmemory';
    }

    protected function userResource(): string
    {
        return HookedRowsMtmUserResource::class;
    }

    protected function advertiserResource(): string
    {
        return NamingMtmAdvertiserResource::class;
    }

    protected function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        parent::configureContainer($container, $loader, $builder);
        $container->extension('json_api', ['atomic_operations' => ['enabled' => true]]);
    }
}
