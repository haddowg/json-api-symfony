<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiBundle\JsonApiBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/**
 * Serves {@see AkFixtures} from in-memory stores keyed by each row's rendered id. Nothing
 * hides the artist named `Hidden` here.
 */
final class AkInMemoryKernel extends AkDoctrineKernel
{
    private const array SLICES = ['ak-artists' => 'artists', 'ak-albums' => 'albums', 'ak-labels' => 'labels', 'ak-plays' => 'plays', 'ak-pins' => 'pins', 'ak-playlists' => 'playlists', 'ak-reviews' => 'reviews', 'ak-venues' => 'venues', 'ak-stations' => 'stations', 'ak-tapes' => 'tapes'];

    /**
     * @var array<string, InMemoryDataProvider>|null
     */
    private static ?array $providers = null;

    /**
     * Seeds every store afresh.
     */
    public static function reset(): void
    {
        $graph = AkFixtures::graph(true);
        $coordinator = new InMemorySnapshotCoordinator();
        self::$providers = [];
        foreach (self::SLICES as $type => $slice) {
            $items = [];
            foreach ($graph[$slice] as $item) {
                if (!$item instanceof AkArtist || $item->name !== 'Hidden') {
                    $items[self::idOf($item)] = $item;
                }
            }
            self::$providers[$type] = new InMemoryDataProvider($type, $items, self::idOf(...), coordinator: $coordinator);
        }
        $rows = [];
        foreach ($graph['credits'] as $credit) {
            $rows[\spl_object_id($credit->album)][self::idOf($credit->artist)] = ['role' => $credit->role, 'since' => $credit->since, 'weight' => $credit->weight];
        }
        foreach ($graph['albums'] as $album) {
            if (isset($rows[\spl_object_id($album)])) {
                self::$providers['ak-albums']->store()->writePivotRows($album, 'credited', $rows[\spl_object_id($album)]);
            }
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
            static fn(): object => match ($type) {
                'ak-artists' => new AkArtist(),
                'ak-albums' => self::newAlbum(),
                'ak-labels' => new AkLabel(),
                'ak-plays' => new AkPlay(),
                'ak-pins' => new AkPin(),
                'ak-reviews' => new AkReview(),
                'ak-venues' => new AkVenue(),
                'ak-stations' => new AkStation(),
                'ak-tapes' => new AkTape(),
                default => new AkPlaylist(),
            },
            static fn(string $relatedType, string $id): ?object => isset(self::SLICES[$relatedType]) ? self::provider($relatedType)->fetchOne($relatedType, $id) : null,
        );
    }

    private static function newAlbum(): AkAlbum
    {
        $album = new AkAlbum();
        $album->features = [];

        return $album;
    }

    private static function idOf(object $item): string
    {
        return match (true) {
            $item instanceof AkArtist, $item instanceof AkAlbum => StoredIdForms::comparable($item->identifier),
            $item instanceof AkLabel => $item->id,
            $item instanceof AkVenue => (new AkVenueCodeEncoder())->encode($item->code),
            $item instanceof AkStation => (string) $item->number,
            $item instanceof AkTape => (string) $item->identifier?->toRfc4122(),
            $item instanceof AkPlay, $item instanceof AkPin, $item instanceof AkPlaylist, $item instanceof AkReview => (string) $item->id,
            default => '',
        };
    }

    protected function doctrine(): bool
    {
        return false;
    }

    protected function name(): string
    {
        return 'alternate-key-memory';
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        foreach ([AkArtistResource::class, AkAlbumResource::class, AkLabelResource::class, AkPlayResource::class, AkPinResource::class, AkPlaylistResource::class, AkReviewResource::class, AkVenueResource::class, AkStationResource::class, AkTapeResource::class] as $class) {
            $services->set($class);
        }

        foreach (\array_keys(self::SLICES) as $type) {
            $services->set('test.' . $type . '_provider', InMemoryDataProvider::class)->factory([self::class, 'provider'])->args([$type])->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            $services->set('test.' . $type . '_persister', InMemoryDataPersister::class)
                ->factory([self::class, 'persister'])
                ->args([$type])
                ->tag(JsonApiBundle::DATA_PERSISTER_TAG);
        }
    }
}
