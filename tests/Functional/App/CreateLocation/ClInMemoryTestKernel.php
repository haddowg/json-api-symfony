<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CreateLocation;

use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class ClInMemoryTestKernel extends ClDoctrineTestKernel
{
    public static function provider(string $type): InMemoryDataProvider
    {
        return new InMemoryDataProvider($type, [], static fn(object $item): string => $item instanceof ClNote || $item instanceof ClSignal || $item instanceof ClBeacon ? $item->id : '');
    }

    public static function persister(string $type, InMemoryDataProvider $provider): InMemoryDataPersister
    {
        return new InMemoryDataPersister($type, $provider->store(), static fn(): object => match ($type) {
            'cl-notes' => new ClNote(),
            'cl-signals' => new ClSignal(),
            default => new ClBeacon(),
        });
    }

    protected function doctrine(): bool
    {
        return false;
    }

    protected function name(): string
    {
        return 'create-location-inmemory';
    }

    protected function configureData(ContainerConfigurator $container, ServicesConfigurator $services): void
    {
        $services->set(ClNoteResource::class);
        $services->set(InMemoryClSignalResource::class);
        $services->set(ClBeaconResource::class);

        foreach (['cl-notes', 'cl-signals', 'cl-beacons'] as $type) {
            $services->set('test.' . $type . '_provider', InMemoryDataProvider::class)
                ->factory([self::class, 'provider'])
                ->args([$type])
                ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            $services->set('test.' . $type . '_persister', InMemoryDataPersister::class)
                ->factory([self::class, 'persister'])
                ->args([$type, service('test.' . $type . '_provider')])
                ->tag(JsonApiBundle::DATA_PERSISTER_TAG);
        }
    }
}
