<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/**
 * {@see AkWrappedKernel} whose wrapping providers hide the artist named `Hidden` and the
 * label named `One` themselves, where Doctrine would serve them. Labels' Ids read the
 * primary key.
 */
final class AkHidingWrappedKernel extends AkDoctrineKernel
{
    protected function name(): string
    {
        return 'alternate-key-hiding-wrapper';
    }

    /**
     * A Doctrine filter or sort can't reach through artists another provider hides.
     */
    protected function albumResource(): string
    {
        return AkUnreachingAlbumResource::class;
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        parent::configureData($container, $services);
        $services->set(AkWrappingArtistProvider::class)->arg('$hidden', 'Hidden');
        $services->set('test.ak_label_wrapper', AkWrappingArtistProvider::class)->arg('$hidden', 'One')->arg('$type', 'ak-labels');
        $services->set(AkHiddenArtistsExtension::class)->arg('$types', ['ak-venues']);
    }
}
