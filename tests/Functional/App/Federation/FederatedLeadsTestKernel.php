<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Federation;

use haddowg\JsonApi\Remote\RemoteResourceObject;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use haddowg\JsonApiBundle\Tests\Functional\App\PinnedConfigDefaults;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Serves local {@see LeadResource} leads from the in-memory provider. Each lead relates
 * to `campaigns`, which the `crm` owner serves, and to `invoices`, which the `billing`
 * owner serves. Every read goes through the {@see RecordingOwnersTransport}.
 */
final class FederatedLeadsTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new JsonApiBundle();
    }

    public function getProjectDir(): string
    {
        $dir = \sys_get_temp_dir() . '/json-api-symfony-tests/federated-leads-app';
        if (!\is_dir($dir . '/config')) {
            \mkdir($dir . '/config', 0o777, true);
        }

        return $dir;
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/federated-leads-cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/federated-leads-log';
    }

    public static function leads(): InMemoryDataProvider
    {
        return new InMemoryDataProvider('leads', [
            '1' => new Lead('1', 'Ada', RemoteResourceObject::identifier('campaigns', 'c1'), RemoteResourceObject::identifier('invoices', 'i1')),
            '2' => new Lead('2', 'Grace', RemoteResourceObject::identifier('campaigns', 'c2'), RemoteResourceObject::identifier('invoices', 'i2')),
            '3' => new Lead('3', 'Edsger', RemoteResourceObject::identifier('campaigns', 'c1')),
        ]);
    }

    protected function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        $container->extension('framework', [
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'router' => ['utf8' => true],
        ]);
        PinnedConfigDefaults::apply($container, $builder);

        $container->extension('json_api', [
            'base_uri' => 'https://example.test',
            'version' => '1.1',
            'federation' => [
                'remote_types' => ['default' => [__DIR__ . '/remote']],
                'transport' => RecordingOwnersTransport::class,
            ],
        ]);

        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();

        $services->set(RecordingOwnersTransport::class)->public();
        $services->set(LeadResource::class);
        $services->set('test.leads_provider', InMemoryDataProvider::class)
            ->factory([self::class, 'leads'])
            ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', JsonApiRouteLoader::ROUTE_TYPE);
    }
}
