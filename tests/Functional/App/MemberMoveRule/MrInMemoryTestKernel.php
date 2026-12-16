<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class MrInMemoryTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @var array<string, InMemoryDataProvider>|null
     */
    private static ?array $providers = null;

    /**
     * Seeds both stores afresh from {@see MrSeed}.
     */
    public static function reset(): void
    {
        $seed = MrSeed::build();
        $coordinator = new InMemorySnapshotCoordinator();
        $identify = static fn(object $row): string => ($row instanceof MrShelf || $row instanceof MrBook) && $row->id !== null ? (string) $row->id : '';
        $assign = static function (object $row, string $id): void {
            \assert($row instanceof MrShelf || $row instanceof MrBook);
            $row->id = (int) $id;
        };

        self::$providers = [];
        foreach (['mr-shelves' => $seed['shelves'], 'mr-books' => $seed['books']] as $type => $rows) {
            $byId = [];
            foreach ($rows as $index => $row) {
                $row->id = $index + 1;
                $byId[(string) $row->id] = $row;
            }
            self::$providers[$type] = new InMemoryDataProvider($type, $byId, $identify, $assign, coordinator: $coordinator);
        }
    }

    public static function provider(string $type): InMemoryDataProvider
    {
        if (self::$providers === null) {
            self::reset();
        }
        \assert(self::$providers !== null);

        return self::$providers[$type];
    }

    public static function persister(string $type): InMemoryDataPersister
    {
        return new InMemoryDataPersister(
            $type,
            self::provider($type)->store(),
            static fn(): object => $type === 'mr-shelves' ? new MrShelf() : new MrBook(),
            static fn(string $relatedType, string $id): ?object => \in_array($relatedType, ['mr-shelves', 'mr-books'], true) ? self::provider($relatedType)->fetchOne($relatedType, $id) : null,
        );
    }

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
        $dir = \sys_get_temp_dir() . '/json-api-symfony-tests/member-move-rule-in-memory-app';
        if (!\is_dir($dir . '/config')) {
            \mkdir($dir . '/config', 0o777, true);
        }

        return $dir;
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/member-move-rule-in-memory-cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/member-move-rule-in-memory-log';
    }

    protected function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        MrKernelConfig::apply($container, $builder);

        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();

        $services->set(MrShelfResource::class);
        $services->set(MrBookResource::class);
        foreach (['mr-shelves', 'mr-books'] as $type) {
            $services->set('test.provider.' . $type, InMemoryDataProvider::class)
                ->factory([self::class, 'provider'])
                ->args([$type])
                ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            $services->set('test.persister.' . $type, InMemoryDataPersister::class)
                ->factory([self::class, 'persister'])
                ->args([$type])
                ->tag(JsonApiBundle::DATA_PERSISTER_TAG);
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', JsonApiRouteLoader::ROUTE_TYPE);
    }
}
