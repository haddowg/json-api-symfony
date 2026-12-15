<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMove;

use haddowg\JsonApi\Exception\ClassListErrorSource;
use haddowg\JsonApiBundle\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiBundle\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiBundle\JsonApiBundle;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\ForeignKeyDoctrineTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\ForeignKeyInMemoryTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\InMemoryFkItemResource;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\InMemoryFkMemberResource;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\InMemoryFkNoteResource;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\InMemoryFkProfileResource;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\InMemoryFkSecretResource;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\InMemoryFkTeamResource;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/**
 * The in-memory foreign-key kernel's stores, with `fk-squads` and the documented
 * {@see MemberLocked} error added.
 */
final class MemberMoveInMemoryTestKernel extends ForeignKeyDoctrineTestKernel
{
    private const array TYPES = ['fk-items', 'fk-notes', 'fk-profiles', 'fk-secrets', 'fk-teams', 'fk-members'];

    private static ?InMemoryDataProvider $squads = null;

    public static function reset(): void
    {
        ForeignKeyInMemoryTestKernel::reset();
        self::$squads = null;
    }

    public static function squads(): InMemoryDataProvider
    {
        return self::$squads ??= new InMemoryDataProvider(
            'fk-squads',
            [],
            static fn(object $squad): string => $squad instanceof Squad && $squad->id !== null ? (string) $squad->id : '',
            static function (object $squad, string $id): void {
                \assert($squad instanceof Squad);
                $squad->id = (int) $id;
            },
        );
    }

    public static function squadPersister(): SquadPersister
    {
        $members = ForeignKeyInMemoryTestKernel::provider('fk-members');

        return new SquadPersister(
            new InMemoryDataPersister(
                'fk-squads',
                self::squads()->store(),
                static fn(): Squad => new Squad(),
                static fn(string $type, string $id): ?object => $type === 'fk-members' ? $members->fetchOne($type, $id) : null,
            ),
            self::squads(),
            $members,
        );
    }

    protected function doctrine(): bool
    {
        return false;
    }

    protected function name(): string
    {
        return 'member-move-inmemory';
    }

    protected function configureData(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        $services->set(InMemoryFkItemResource::class);
        $services->set(InMemoryFkNoteResource::class);
        $services->set(InMemoryFkProfileResource::class);
        $services->set(InMemoryFkSecretResource::class);
        $services->set(InMemoryFkTeamResource::class);
        $services->set(InMemoryFkMemberResource::class);
        foreach (self::TYPES as $type) {
            $services->set('test.provider.' . $type, InMemoryDataProvider::class)
                ->factory([ForeignKeyInMemoryTestKernel::class, 'provider'])
                ->args([$type])
                ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
            $services->set('test.persister.' . $type, InMemoryDataPersister::class)
                ->factory([ForeignKeyInMemoryTestKernel::class, 'persister'])
                ->args([$type])
                ->tag(JsonApiBundle::DATA_PERSISTER_TAG);
        }

        $services->set(InMemorySquadResource::class);
        $services->set('test.provider.fk-squads', InMemoryDataProvider::class)
            ->factory([self::class, 'squads'])
            ->tag(JsonApiBundle::DATA_PROVIDER_TAG);
        $services->set('test.persister.fk-squads', SquadPersister::class)
            ->factory([self::class, 'squadPersister'])
            ->tag(JsonApiBundle::DATA_PERSISTER_TAG);
        $services->set('test.member_locked_source', ClassListErrorSource::class)->args([MemberLocked::class]);
        $services->set(KeepLockedMembers::class);
    }
}
