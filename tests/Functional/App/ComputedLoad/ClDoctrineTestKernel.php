<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\DBAL\Logging\Middleware as DbalLoggingMiddleware;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The Doctrine kernel: the closures return lazy proxies, a query extension hides team 2,
 * and every statement is counted by a {@see QueryCountingLogger}.
 */
final class ClDoctrineTestKernel extends AbstractClKernel
{
    protected function dataBundles(): iterable
    {
        yield new DoctrineBundle();
    }

    protected function name(): string
    {
        return 'computed-load-doctrine';
    }

    protected function entities(): array
    {
        return [
            ClUserResource::class => ClUser::class,
            ClTeamResource::class => ClTeam::class,
            ClFolderResource::class => ClFolder::class,
            ClImportResource::class => ClImport::class,
            ClBadgeResource::class => ClBadge::class,
        ];
    }

    protected function configureData(ContainerConfigurator $container, ContainerBuilder $builder, DefaultsConfigurator $services): void
    {
        $orm = [
            'auto_generate_proxy_classes' => true,
            'report_fields_where_declared' => true,
            'auto_mapping' => false,
            'mappings' => [
                'ComputedLoad' => [
                    'type' => 'attribute',
                    'dir' => __DIR__,
                    'prefix' => __NAMESPACE__,
                    'is_bundle' => false,
                ],
            ],
        ];

        // Symfony 8 dropped LazyGhostTrait; Doctrine then needs native lazy objects.
        if (!\trait_exists(\Symfony\Component\VarExporter\LazyGhostTrait::class)) {
            $orm['enable_native_lazy_objects'] = true;
        }

        $container->extension('doctrine', [
            'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true],
            'orm' => $orm,
        ]);

        $services->set(ClLookup::class, DoctrineClLookup::class);
        $services->set(HiddenTeamsExtension::class);
        $services->set(PreloadFolderImportsExtension::class);

        $services->set(QueryCountingLogger::class)->public();
        $services->set(DbalLoggingMiddleware::class)
            ->args([new Reference(QueryCountingLogger::class)])
            ->tag('doctrine.middleware');
    }
}
