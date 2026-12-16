<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use haddowg\JsonApi\Exception\ClassListErrorSource;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\ForeignKeyDoctrineTestKernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/**
 * The Doctrine foreign-key kernel with `fk-squads`, the documented {@see MemberLocked} error
 * and the {@see KeepLockedMembers} listener added.
 */
final class MemberMoveDoctrineTestKernel extends ForeignKeyDoctrineTestKernel
{
    protected function name(): string
    {
        return 'member-move-doctrine';
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        parent::configureData($container, $services);

        $container->extension('doctrine', [
            'orm' => [
                'mappings' => [
                    'MemberMove' => [
                        'type' => 'attribute',
                        'dir' => __DIR__,
                        'prefix' => __NAMESPACE__,
                        'is_bundle' => false,
                    ],
                ],
            ],
        ]);

        $services->set(DoctrineSquadResource::class);
        $services->set('test.member_locked_source', ClassListErrorSource::class)->args([MemberLocked::class]);
        $services->set(KeepLockedMembers::class);
    }
}
