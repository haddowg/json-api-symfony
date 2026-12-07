<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Examples\MusicCatalog\Tests;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * The example app with `json_api.doctrine.window_functions` off, so the Doctrine provider
 * reads windowed pages one parent or partition at a time.
 */
final class WithoutWindowFunctionsKernel extends Kernel
{
    use MicroKernelTrait;

    private const string EXAMPLE_DIR = __DIR__ . '/..';

    public function getProjectDir(): string
    {
        return \realpath(self::EXAMPLE_DIR) ?: self::EXAMPLE_DIR;
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-examples/music-catalog-no-window-functions-cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-examples/music-catalog-no-window-functions-log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $configDir = $this->getProjectDir() . '/config';

        $container->import($configDir . '/{packages}/*.{php,yaml}');
        $container->import($configDir . '/services.yaml');

        $container->extension('json_api', ['doctrine' => ['window_functions' => false]]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import($this->getProjectDir() . '/config/routes/json_api.yaml');
    }
}
