<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class BcInMemoryTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * Writes the parents through a persister that can't transact, which must fail the build.
     */
    public static bool $plainParents = false;

    /**
     * @return iterable<\Symfony\Component\HttpKernel\Bundle\BundleInterface>
     */
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new JsonApiBundle();
    }

    public function getProjectDir(): string
    {
        $dir = \sys_get_temp_dir() . '/json-api-symfony-tests/before-commit-in-memory-app';
        if (!\is_dir($dir . '/config')) {
            \mkdir($dir . '/config', 0o777, true);
        }

        return $dir;
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/before-commit-in-memory-cache/' . $this->environment . (self::$plainParents ? '-plain' : '');
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/before-commit-in-memory-log';
    }

    protected function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        BcKernelConfig::apply($container, $builder);

        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();

        $services->set(BcInMemoryEntries::class);
        $services->alias(BcEntries::class, BcInMemoryEntries::class);
        $services->set(BcParentResource::class);
        $services->set(BcEntryResource::class);

        $services->set('test.bc_parents_provider', InMemoryDataProvider::class)
            ->factory([BcFactory::class, 'parents'])
            ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
        $services->set('test.bc_entries_provider', InMemoryDataProvider::class)
            ->factory([BcFactory::class, 'entries'])
            ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
        $services->set('test.bc_entries_persister', InMemoryDataPersister::class)
            ->factory([BcFactory::class, 'entriesPersister'])
            ->tag(JsonApiBundle::DATA_PERSISTER_TAG);

        if (self::$plainParents) {
            $services->set('test.bc_parents_inner', InMemoryDataPersister::class)
                ->factory([BcFactory::class, 'parentsPersister']);
            $services->set(BcPlainPersister::class)
                ->arg('$inner', service('test.bc_parents_inner'))
                ->tag(JsonApiBundle::DATA_PERSISTER_TAG, ['priority' => 10]);
        } else {
            $services->set('test.bc_parents_persister', InMemoryDataPersister::class)
                ->factory([BcFactory::class, 'parentsPersister'])
                ->tag(JsonApiBundle::DATA_PERSISTER_TAG);
        }

        BcKernelConfig::services($services);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', JsonApiRouteLoader::ROUTE_TYPE);
    }
}
