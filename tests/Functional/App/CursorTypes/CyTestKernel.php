<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\DBAL\Types\DateImmutableType;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\TimeImmutableType;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use haddowg\JsonApiBundle\Tests\Functional\App\PinnedConfigDefaults;
use Symfony\Bridge\Doctrine\Types\DatePointType;
use Symfony\Bridge\Doctrine\Types\DayPointType;
use Symfony\Bridge\Doctrine\Types\TimePointType;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Serves `cy-sets` and `cy-tracks` over Doctrine.
 */
final class CyTestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new JsonApiBundle();
    }

    public function getProjectDir(): string
    {
        $dir = \sys_get_temp_dir() . '/json-api-symfony-tests/' . $this->name() . '-app';
        if (!\is_dir($dir . '/config')) {
            \mkdir($dir . '/config', 0o777, true);
        }

        return $dir;
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/' . $this->name() . '-cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/' . $this->name() . '-log';
    }

    private function name(): string
    {
        return 'cursor-types';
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
        ]);

        $services = $container->services();
        $services->defaults()->autowire()->autoconfigure();

        $this->configureData($container, $services);
    }

    private function configureData(ContainerConfigurator $container, ServicesConfigurator $services): void
    {
        $orm = [
            'auto_generate_proxy_classes' => true,
            'report_fields_where_declared' => true,
            'auto_mapping' => false,
            'mappings' => [
                'CursorTypes' => [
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
            'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true, 'types' => [
                'cy_rank' => CyRankType::class,
                'cy_number' => CyNumberType::class,
                'cy_candidate' => CyCandidateType::class,
                'cy_secret' => CySecretType::class,
                'cy_sealed' => CySealedType::class,
                'cy_grade' => CyGradeType::class,
                'cy_price' => CyPriceType::class,
                'cy_moment' => CyMomentType::class,
                'uuid' => UuidType::class,
                'ulid' => UlidType::class,
                // A bridge without one of these tests the type it extends.
                'date_point' => \class_exists(DatePointType::class) ? DatePointType::class : DateTimeImmutableType::class,
                'day_point' => \class_exists(DayPointType::class) ? DayPointType::class : DateImmutableType::class,
                'time_point' => \class_exists(TimePointType::class) ? TimePointType::class : TimeImmutableType::class,
            ]],
            'orm' => $orm,
        ]);

        $services->set(CySetResource::class)->tag(JsonApiBundle::RESOURCE_TAG, ['entity' => CySet::class]);
        $services->set(CyTrackResource::class)->tag(JsonApiBundle::RESOURCE_TAG, ['entity' => CyTrack::class]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', JsonApiRouteLoader::ROUTE_TYPE);
    }
}
