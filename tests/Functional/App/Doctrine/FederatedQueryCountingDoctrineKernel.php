<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\DBAL\Logging\Middleware as DbalLoggingMiddleware;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use haddowg\JsonApiBundle\Tests\Functional\App\Federation\RecordingOwnersTransport;
use haddowg\JsonApiBundle\Tests\Functional\App\PinnedConfigDefaults;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Zenstruck\Foundry\ZenstruckFoundryBundle;

/**
 * The {@see QueryCountingDoctrineKernel}'s article graph and query log, booted in two
 * environments: `test` serves it alone, and `federated` also registers remote types, so
 * the remote data provider, which defers its reads, is in the provider registry. Every
 * remote read would go through the {@see RecordingOwnersTransport}; the local graph makes
 * none.
 */
final class FederatedQueryCountingDoctrineKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @return iterable<\Symfony\Component\HttpKernel\Bundle\BundleInterface>
     */
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new ZenstruckFoundryBundle();
        yield new JsonApiBundle();
    }

    public function getProjectDir(): string
    {
        $dir = \sys_get_temp_dir() . '/json-api-symfony-tests/doctrine-federated-count-app';
        if (!\is_dir($dir . '/config')) {
            \mkdir($dir . '/config', 0o777, true);
        }

        return $dir;
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/doctrine-federated-count-cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/doctrine-federated-count-log';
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

        $orm = [
            'auto_generate_proxy_classes' => true,
            'report_fields_where_declared' => true,
            'auto_mapping' => false,
            'mappings' => [
                'JsonApiTestApp' => [
                    'type' => 'attribute',
                    'dir' => __DIR__,
                    'prefix' => 'haddowg\JsonApiBundle\Tests\Functional\App\Doctrine',
                    'is_bundle' => false,
                ],
            ],
        ];

        if (!\trait_exists(\Symfony\Component\VarExporter\LazyGhostTrait::class)) {
            $orm['enable_native_lazy_objects'] = true;
        }

        $container->extension('doctrine', [
            'dbal' => [
                'driver' => 'pdo_sqlite',
                'memory' => true,
            ],
            'orm' => $orm,
        ]);

        $jsonApi = [
            'base_uri' => 'https://example.test',
            'version' => '1.1',
        ];
        if ($this->environment === 'federated') {
            $jsonApi['federation'] = [
                'remote_types' => ['default' => [\dirname(__DIR__) . '/Federation/remote']],
                'transport' => RecordingOwnersTransport::class,
            ];
        }
        $container->extension('json_api', $jsonApi);

        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();

        // The query-counting logger (public so the test reads its count back) and
        // the DBAL logging middleware it backs, tagged so DoctrineBundle wraps the
        // connection driver with it.
        $services->set(QueryCountingLogger::class)->public();
        $services->set(RecordingOwnersTransport::class)->public();
        $services->set(DbalLoggingMiddleware::class)
            ->args([new Reference(QueryCountingLogger::class)])
            ->tag('doctrine.middleware');

        // Only the article graph the count probe needs.
        $services->set(DoctrineArticleResource::class);
        $services->set(DoctrineAuthorResource::class);
        $services->set(DoctrineCommentResource::class);
        // A second type over the SAME ArticleEntity with pagination disabled — the
        // Fetch-all witness (renders meta.total with no COUNT).
        $services->set(UnpaginatedArticleResource::class);
        // A second type over the SAME CommentEntity linking each comment to its article,
        // so an `?include=article` reaches the article level's withData() comments.
        $services->set(ArticleCommentResource::class);
        // The pivot `playlists.tracks`, for the pivot write budget.
        $services->set(DoctrinePlaylistResource::class);
        $services->set(DoctrineTrackResource::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', JsonApiRouteLoader::ROUTE_TYPE);
    }
}
