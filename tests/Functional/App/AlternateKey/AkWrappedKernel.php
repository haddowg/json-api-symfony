<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/**
 * {@see AkDoctrineKernel} with `ak-artists` served by {@see AkWrappingArtistProvider}.
 */
final class AkWrappedKernel extends AkDoctrineKernel
{
    protected function name(): string
    {
        return 'alternate-key-wrapped';
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        parent::configureData($container, $services);
        $services->set(AkWrappingArtistProvider::class);
        // A Doctrine query can't apply a scope another provider owns, so the artists go unscoped.
        $services->set(AkHiddenArtistsExtension::class)->arg('$types', ['ak-venues']);
    }
}
