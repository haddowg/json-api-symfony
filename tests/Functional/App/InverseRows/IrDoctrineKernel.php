<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\DBAL\Logging\Middleware as DbalLoggingMiddleware;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Serves {@see IrFixtures} over Doctrine, the hidden playlist left out by
 * {@see IrHiddenPlaylistsExtension}.
 */
class IrDoctrineKernel extends IrKernel
{
    protected function name(): string
    {
        return 'inverse-rows-doctrine';
    }

    protected function dataBundles(): iterable
    {
        yield new DoctrineBundle();
    }

    protected function mapsEntities(): bool
    {
        return true;
    }

    protected function windowFunctions(): bool
    {
        return true;
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        $orm = [
            'auto_generate_proxy_classes' => true,
            'report_fields_where_declared' => true,
            'auto_mapping' => false,
            'mappings' => [
                'InverseRows' => [
                    'type' => 'attribute',
                    'dir' => __DIR__,
                    'prefix' => __NAMESPACE__,
                    'is_bundle' => false,
                ],
            ],
        ];
        if (!\trait_exists(\Symfony\Component\VarExporter\LazyGhostTrait::class)) {
            $orm['enable_native_lazy_objects'] = true;
        }

        $container->extension('doctrine', [
            'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true, 'types' => ['uuid' => \Symfony\Bridge\Doctrine\Types\UuidType::class]],
            'orm' => $orm,
        ]);
        $container->extension('json_api', ['doctrine' => ['window_functions' => $this->windowFunctions()]]);

        $services->set(QueryCountingLogger::class)->public();
        $services->set(DbalLoggingMiddleware::class)
            ->args([new Reference(QueryCountingLogger::class)])
            ->tag('doctrine.middleware');
        $services->set(IrHiddenPlaylistsExtension::class);
    }
}
