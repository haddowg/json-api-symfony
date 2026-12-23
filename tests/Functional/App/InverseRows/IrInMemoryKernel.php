<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/**
 * Serves {@see IrFixtures} from in-memory stores, the hidden playlist left out by
 * {@see IrVisiblePlaylistsProvider}.
 */
final class IrInMemoryKernel extends IrKernel
{
    /**
     * @var array<string, InMemoryDataProvider>|null
     */
    private static ?array $providers = null;

    public static function reset(): void
    {
        self::$providers = [];
        foreach (IrFixtures::graph() as $type => $objects) {
            if ($type === 'rows') {
                continue;
            }
            $items = [];
            foreach ($objects as $object) {
                $items[IrFixtures::idOf($object)] = $object;
            }
            self::$providers[$type] = new InMemoryDataProvider($type, $items, IrFixtures::idOf(...));
        }
    }

    public static function provider(string $type): InMemoryDataProvider
    {
        if (self::$providers === null) {
            self::reset();
        }

        return self::$providers[$type] ?? throw new \LogicException($type);
    }

    public static function persister(string $type): InMemoryDataPersister
    {
        return new InMemoryDataPersister(
            $type,
            self::provider($type)->store(),
            static fn(): object => $type === 'tracks' ? new IrTrack() : new IrPlaylist(),
            static fn(string $relatedType, string $id): ?object => self::provider($relatedType)->fetchOne($relatedType, $id),
        );
    }

    protected function name(): string
    {
        return 'inverse-rows-memory';
    }

    protected function dataBundles(): iterable
    {
        return [];
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        foreach (self::ENTITIES as $resource => $entity) {
            $type = $resource::$type;
            $services->set('test.ir_provider.' . $type, $type === 'playlists' ? IrVisiblePlaylistsProvider::class : InMemoryDataProvider::class)
                ->factory($type === 'playlists' ? [IrVisiblePlaylistsProvider::class, 'create'] : [self::class, 'provider'])
                ->args($type === 'playlists' ? [] : [$type])
                ->autoconfigure(false)
                ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            $services->set('test.ir_persister.' . $type, InMemoryDataPersister::class)
                ->factory([self::class, 'persister'])
                ->args([$type])
                ->tag(JsonApiBundle::DATA_PERSISTER_TAG);
        }
    }
}
