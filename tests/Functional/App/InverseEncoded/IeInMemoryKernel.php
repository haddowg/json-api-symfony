<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

/**
 * Serves {@see IeCatalog} from in-memory stores, the hidden owners left out by
 * {@see IeVisibleProvider}.
 */
final class IeInMemoryKernel extends IeDoctrineKernel
{
    /**
     * @var array<string, InMemoryDataProvider>
     */
    private static array $providers = [];

    public static function reset(): void
    {
        foreach (IeCatalog::graph() as $type => $objects) {
            if ($type === 'rows') {
                continue;
            }
            $items = [];
            foreach ($objects as $object) {
                $items[self::idOf($object)] = $object;
            }
            self::$providers[$type] = new InMemoryDataProvider($type, $items, self::idOf(...));
        }
    }

    public static function provider(string $type): InMemoryDataProvider
    {
        if (self::$providers === []) {
            self::reset();
        }

        return self::$providers[$type] ?? throw new \LogicException($type);
    }

    private static function idOf(object $item): string
    {
        return match (true) {
            $item instanceof IeClip => 'clip-' . $item->id,
            $item instanceof IeMixtape => 'mixtape-' . $item->id,
            $item instanceof IeReel, $item instanceof IeTune, $item instanceof IeShelf => (string) $item->id,
            default => '',
        };
    }

    protected function dataBundles(): iterable
    {
        return [];
    }

    protected function name(): string
    {
        return 'inverse-encoded-memory';
    }

    protected function configureData(ContainerConfigurator $container, ServicesConfigurator $services): void
    {
        foreach (\array_keys(self::ENTITIES) as $resource) {
            $type = $resource::$type;
            $services->set($resource)->tag(JsonApiBundle::RESOURCE_TAG, ['read_only' => true]);
            $scoped = $type === 'mixtapes' || $type === 'shelves';
            $provider = $services->set('test.ie_provider.' . $type, $scoped ? IeVisibleProvider::class : InMemoryDataProvider::class)
                ->args([$type])
                ->autoconfigure(false)
                ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            if (!$scoped) {
                $provider->factory([self::class, 'provider']);
            }
        }
    }
}
