<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ReadOnlyRelationshipRejection;

use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use haddowg\JsonApiBundle\Tests\Functional\App\PinnedConfigDefaults;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * The configuration both kernels share. The default server rejects read-only
 * relationships, `inherits` under `/inherits` takes that from it, and `lax` under `/lax`
 * turns it off. Only `both` under `/both` rejects read-only attributes as well.
 */
final class RoKernelConfig
{
    public static function apply(ContainerConfigurator $container, ContainerBuilder $builder): void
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
            'atomic_operations' => ['enabled' => true],
            'reject_read_only_relationships' => true,
            'servers' => [
                'lax' => ['reject_read_only_relationships' => false],
                'inherits' => [],
                'both' => ['reject_read_only_attributes' => true],
            ],
        ]);
    }

    public static function services(DefaultsConfigurator $services): void
    {
        $services->set(DraftRoNote::class);
        $services->set(LaxDraftRoNote::class);
    }

    public static function routes(RoutingConfigurator $routes): void
    {
        $routes->import('.', JsonApiRouteLoader::ROUTE_TYPE);
        $routes->import('lax', JsonApiRouteLoader::ROUTE_TYPE)->prefix('/lax');
        $routes->import('inherits', JsonApiRouteLoader::ROUTE_TYPE)->prefix('/inherits');
        $routes->import('both', JsonApiRouteLoader::ROUTE_TYPE)->prefix('/both');
    }
}
