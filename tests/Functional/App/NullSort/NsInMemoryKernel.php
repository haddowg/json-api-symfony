<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\NullSort;

use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/**
 * Serves {@see NsFixtures} from in-memory stores.
 */
final class NsInMemoryKernel extends NsDoctrineKernel
{
    /**
     * @var array<string, InMemoryDataProvider>|null
     */
    private static ?array $providers = null;

    public static function provider(string $type): InMemoryDataProvider
    {
        if (self::$providers === null) {
            $graph = NsFixtures::graph(true);
            $charts = [];
            foreach ($graph['charts'] as $chart) {
                $charts[$chart->id] = $chart;
            }
            $songs = [];
            foreach ($graph['songs'] as $song) {
                $songs[$song->id] = $song;
            }
            self::$providers = [
                'ns-charts' => new InMemoryDataProvider('ns-charts', $charts, static fn(object $chart): string => $chart instanceof NsChart ? $chart->id : ''),
                'ns-songs' => new InMemoryDataProvider('ns-songs', $songs, static fn(object $song): string => $song instanceof NsSong ? $song->id : ''),
            ];
            $rows = [];
            foreach ($graph['entries'] as $entry) {
                $rows[$entry->chart->id][$entry->song->id] = ['position' => $entry->position];
            }
            foreach ($rows as $chart => $values) {
                self::$providers['ns-charts']->store()->writePivotRows($charts[$chart], 'entries', $values);
            }
        }

        return self::$providers[$type];
    }

    protected function doctrine(): bool
    {
        return false;
    }

    protected function name(): string
    {
        return 'null-sort-memory';
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        $services->set(InMemoryNsChartResource::class);
        $services->set(InMemoryNsSongResource::class);
        foreach (['ns-charts', 'ns-songs'] as $type) {
            $services->set('test.' . $type . '_provider', InMemoryDataProvider::class)
                ->factory([self::class, 'provider'])
                ->args([$type])
                ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
        }
    }
}
