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
    /**
     * @param array<string, object> $items
     */
    public static function provider(string $type, array $items = []): InMemoryDataProvider
    {
        return new InMemoryDataProvider($type, $items, static fn(object $item): string => $item instanceof ClNote || $item instanceof ClSignal || $item instanceof ClBeacon || $item instanceof ClLog ? $item->id : '');
    }

    public static function persister(string $type, InMemoryDataProvider $provider): InMemoryDataPersister
    {
        return new InMemoryDataPersister($type, $provider->store(), static function () use ($type): object {
            if ($type === 'cl-notes') {
                $note = new ClNote();
                // The in-memory store reads a to-many as a plain list.
                $note->logs = [];

                return $note;
            }

            return $type === 'cl-signals' ? new ClSignal() : new ClBeacon();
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
        $services->set(InMemoryClLogResource::class);
        $services->set('test.cl_fixtures', ClFixtures::class);

        foreach (['cl-notes' => 'notes', 'cl-signals' => null, 'cl-beacons' => null, 'cl-logs' => 'logs'] as $type => $seed) {
            $provider = $services->set('test.' . $type . '_provider', InMemoryDataProvider::class)
                ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            $seed !== null
                ? $provider->factory([service('test.cl_fixtures'), $seed])
                : $provider->factory([self::class, 'provider'])->args([$type]);
            if ($type !== 'cl-logs') {
                $services->set('test.' . $type . '_persister', InMemoryDataPersister::class)
                    ->factory([self::class, 'persister'])
                    ->args([$type, service('test.' . $type . '_provider')])
                    ->tag(JsonApiBundle::DATA_PERSISTER_TAG);
            }
        }
    }
}
