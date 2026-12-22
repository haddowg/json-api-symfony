<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\DBAL\Logging\Middleware as DbalLoggingMiddleware;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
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

/**
 * Serves teams from Doctrine. {@see $variant} swaps in a misdeclared cursor sort, which
 * fails `cache:warmup`: `unkeyable` declares a sort without a keyset value, `orderOnly`
 * registers an arm for the team sorts that can't key a cursor page.
 */
final class KeysetDqlDoctrineTestKernel extends Kernel
{
    use MicroKernelTrait;

    public static string $variant = 'keyed';

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new JsonApiBundle();
    }

    public function getProjectDir(): string
    {
        $dir = \sys_get_temp_dir() . '/json-api-symfony-tests/keyset-dql-doctrine-app';
        if (!\is_dir($dir . '/config')) {
            \mkdir($dir . '/config', 0o777, true);
        }

        return $dir;
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/keyset-dql-doctrine-cache/' . static::$variant . '/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/keyset-dql-doctrine-log';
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
                'JsonApiKeysetDqlTestApp' => [
                    'type' => 'attribute',
                    'dir' => __DIR__,
                    'prefix' => 'haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql',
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

        $container->extension('json_api', [
            'base_uri' => 'https://example.test',
            'version' => '1.1',
        ]);

        $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure()
            ->set(QueryCountingLogger::class)->public()
            ->set(DbalLoggingMiddleware::class)
                ->args([new Reference(QueryCountingLogger::class)])
                ->tag('doctrine.middleware');

        if (static::$variant === 'queryOrdered') {
            $container->services()
                ->defaults()
                ->autowire()
                ->autoconfigure()
                ->set(QueryOrderedLeagueResource::class)
                ->set(QueryOrderedDivisionResource::class)
                ->set(QueryOrderedTeamResource::class);

            return;
        }

        $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure()
            ->set(DoctrineLeagueResource::class)
            ->set(DoctrineDivisionResource::class)
            ->set(static::$variant === 'unkeyable' ? UnkeyableSortTeamResource::class : DoctrineTeamResource::class)
            ->set(static::$variant === 'orderOnly' ? OrderOnlyTeamSortArm::class : DoctrineTeamSortArm::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', JsonApiRouteLoader::ROUTE_TYPE);
    }
}
