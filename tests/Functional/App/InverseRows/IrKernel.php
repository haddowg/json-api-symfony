<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\BelongsToManyBuilder;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Routing\JsonApiRouteLoader;
use haddowg\JsonApiBundle\Tests\Functional\App\Security\AccessTokenHandler;
use haddowg\JsonApiBundle\Tests\Functional\App\ThroughIn\ThroughInKernelConfig;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Serves {@see IrFixtures}: playlists whose link rows hold tracks, episodes, mixes and
 * clips, and the inverse from each of those.
 */
abstract class IrKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * Which declarations the resources make: `plain`, or one a warm-up refuses.
     */
    public static string $variant = 'plain';

    /**
     * Whether the booted kernel's provider queries link rows, so a sort may read one.
     */
    public static bool $queriesRows = false;

    public const array ENTITIES = [
        IrPlaylistResource::class => IrPlaylist::class,
        IrTrackResource::class => IrTrack::class,
        IrEpisodeResource::class => IrEpisode::class,
        IrMixResource::class => IrMix::class,
        IrClipResource::class => IrClip::class,
        IrSampleResource::class => IrSample::class,
        IrAlbumResource::class => IrAlbum::class,
        IrCuratorResource::class => IrCurator::class,
    ];

    /**
     * An inverse of a relation of `playlists`, which says who may read it in the variant
     * that restricts the forward relation and clears the warm-up.
     */
    public static function inverse(string $name, string $forward): BelongsToManyBuilder
    {
        $relation = BelongsToMany::make($name, 'playlists')->inverseOf($forward);

        return self::$variant === 'forward-secured-cleared' ? $relation->security(read: true) : $relation;
    }

    abstract protected function name(): string;

    /**
     * @return iterable<\Symfony\Component\HttpKernel\Bundle\BundleInterface>
     */
    abstract protected function dataBundles(): iterable;

    abstract protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void;

    public function boot(): void
    {
        self::$queriesRows = $this->mapsEntities();
        parent::boot();
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if (self::secured()) {
            yield new SecurityBundle();
        }
        yield from $this->dataBundles();
        yield new JsonApiBundle();
    }

    public function getProjectDir(): string
    {
        return ThroughInKernelConfig::directory($this->name() . '-app');
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/' . $this->name() . '-cache/' . self::$variant . '/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return \sys_get_temp_dir() . '/json-api-symfony-tests/' . $this->name() . '-log';
    }

    protected function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        ThroughInKernelConfig::apply($container, $builder);
        // A zone other than the stored one, so a pivot date renders converted on every path.
        $container->extension('json_api', ['output_timezone' => 'Europe/Paris', 'atomic_operations' => ['enabled' => true], 'reject_read_only_relationships' => self::$variant === 'rejecting']);

        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();
        $services->set('logger', \haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\CollectingLogger::class)->public();

        $services->set(TallyTracks::class);
        foreach (self::ENTITIES as $resource => $entity) {
            if (self::$variant === 'unregistered-owner' && $resource === IrPlaylistResource::class) {
                continue;
            }
            $tag = $this->mapsEntities() ? ['entity' => $entity] : [];
            if (self::$variant === 'secured' && $resource === IrPlaylistResource::class) {
                $tag['security_list'] = 'is_granted("ROLE_LISTER")';
            }
            if (self::$variant === 'servers') {
                $tag['server'] = $resource === IrPlaylistResource::class ? 'default' : 'default,archive';
            }
            $services->set($resource)->tag(JsonApiBundle::RESOURCE_TAG, $tag);
        }
        if (self::$variant === 'servers') {
            $this->configureServers($container, $services);
        }
        if (self::secured()) {
            $this->configureSecurity($container);
            $services->set(AccessTokenHandler::class);
        }

        $this->configureData($container, $services);
    }

    /**
     * Adds an `archive` server with its own playlists, serving the same classes for every
     * other type, and to the default one the types with no resource: `shows`, a member, and
     * `crates`, an owner.
     */
    private function configureServers(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        $container->extension('json_api', ['servers' => ['archive' => ['base_uri' => 'https://archive.example.test']]]);
        $services->set(IrArchivePlaylistResource::class)
            ->tag(JsonApiBundle::RESOURCE_TAG, ['server' => 'archive'] + ($this->mapsEntities() ? ['entity' => IrPlaylist::class] : []));
        foreach ([IrShowSerializer::class, IrShowRelations::class, IrCrateSerializer::class, IrCrateRelations::class] as $class) {
            $services->set($class);
        }
        foreach (['shows', 'crates'] as $type) {
            $services->set('test.ir_plain_provider.' . $type, InMemoryDataProvider::class)
                ->factory([self::class, 'plainProvider'])
                ->args([$type])
                ->autoconfigure(false)
                ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
        }
    }

    public static function plainProvider(string $type): InMemoryDataProvider
    {
        $items = [];
        foreach ($type === 'shows' ? [new IrShow(1, 'Live'), new IrShow(2, 'Silent')] : IrCrate::all() as $item) {
            $items[$item->id] = $item;
        }

        return new InMemoryDataProvider($type, $items);
    }

    private static function secured(): bool
    {
        return self::$variant === 'secured' || \str_starts_with(self::$variant, 'forward-secured');
    }

    private function configureSecurity(ContainerConfigurator $container): void
    {
        $container->extension('security', [
            'password_hashers' => [\Symfony\Component\Security\Core\User\InMemoryUser::class => ['algorithm' => 'plaintext']],
            'providers' => ['in_memory' => ['memory' => ['users' => [
                'lister' => ['password' => 'pass', 'roles' => ['ROLE_USER', 'ROLE_LISTER']],
                'user' => ['password' => 'pass', 'roles' => ['ROLE_USER']],
            ]]]],
            'firewalls' => ['main' => [
                'pattern' => '^/',
                'stateless' => true,
                'provider' => 'in_memory',
                'access_token' => ['token_handler' => AccessTokenHandler::class],
            ]],
        ]);
    }

    protected function mapsEntities(): bool
    {
        return false;
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', JsonApiRouteLoader::ROUTE_TYPE);
        if (self::$variant === 'servers') {
            $routes->import('archive', JsonApiRouteLoader::ROUTE_TYPE)->prefix('/archive');
        }
    }
}
