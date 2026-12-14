<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder;

use haddowg\JsonApiBundle\DataPersister\Doctrine\DoctrineDataPersister;
use haddowg\JsonApiBundle\JsonApiBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The relation-order app over Doctrine, its shelves written through
 * {@see UpdateSkippingPersister}.
 */
final class OrderSkippedUpdateDoctrineTestKernel extends OrderDoctrineTestKernel
{
    protected function name(): string
    {
        return 'relation-order-doctrine-skipped-update';
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        parent::configureData($container, $services);

        $services->set(UpdateSkippingPersister::class)
            ->args([service(DoctrineDataPersister::class)])
            ->tag(JsonApiBundle::DATA_PERSISTER_TAG, ['priority' => 0]);
    }
}
