<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Tests\Functional\App\IncludeScoping\HidingProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The in-memory kernel: the closures return the stored rows, which have nothing to
 * load, and a hiding provider scopes the teams.
 */
final class ClInMemoryTestKernel extends AbstractClKernel
{
    protected function dataBundles(): iterable
    {
        return [];
    }

    protected function name(): string
    {
        return 'computed-load-inmemory';
    }

    protected function configureData(ContainerConfigurator $container, ContainerBuilder $builder, DefaultsConfigurator $services): void
    {
        $services->set(ClFixtures::class);
        $services->alias(ClLookup::class, ClFixtures::class);

        foreach (['cl-users', 'cl-teams', 'cl-folders', 'cl-imports', 'cl-badges'] as $type) {
            $provider = $services->set('test.cl_provider.' . $type, InMemoryDataProvider::class)
                ->factory([service(ClFixtures::class), 'provider'])
                ->args([$type]);
            if ($type === 'cl-teams') {
                $provider->autoconfigure(false);
                $services->set('test.cl_hiding_provider.' . $type, HidingProvider::class)
                    ->autoconfigure(false)
                    ->args([[$type], service('test.cl_provider.' . $type)])
                    ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            } else {
                $provider->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            }
        }
    }
}
