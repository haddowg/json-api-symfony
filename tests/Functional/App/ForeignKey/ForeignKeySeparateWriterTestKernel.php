<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey;

use haddowg\JsonApiBundle\DataPersister\Doctrine\DoctrineDataPersister;
use haddowg\JsonApiBundle\JsonApiBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The foreign-key kernel on Doctrine, the members written by {@see FkMemberWriter}.
 */
final class ForeignKeySeparateWriterTestKernel extends ForeignKeyDoctrineTestKernel
{
    protected function name(): string
    {
        return 'foreign-key-separate-writer';
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        parent::configureData($container, $services);

        $services->set(FkMemberWriter::class)
            ->args([new Reference(DoctrineDataPersister::class)])
            ->tag(JsonApiBundle::DATA_PERSISTER_TAG, ['priority' => 0]);
    }
}
