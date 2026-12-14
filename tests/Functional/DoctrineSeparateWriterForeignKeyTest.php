<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Event\BeforeUpdateEvent;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\ForeignKeySeed;
use haddowg\JsonApiBundle\Tests\Functional\App\ForeignKey\ForeignKeySeparateWriterTestKernel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A foreign key another type's persister writes waits with the parent's own writes: the team's
 * persister holds it until its update hooks have run, inside the same transaction.
 */
final class DoctrineSeparateWriterForeignKeyTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return ForeignKeySeparateWriterTestKernel::class;
    }

    protected function afterBoot(): void
    {
        $entityManager = $this->entityManager();
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        foreach (ForeignKeySeed::build() as $rows) {
            foreach ($rows as $row) {
                $entityManager->persist($row);
            }
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    #[Group('spec:crud-updating')]
    public function anUpdateHookSeesAMoveAnotherPersisterWritesBeforeItIsStored(): void
    {
        $stored = 'unread';
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(BeforeUpdateEvent::class, function () use (&$stored): void {
            $stored = $this->teamOfMemberThree();
        });

        $response = $this->handle('https://example.test/fk-teams/2', 'PATCH', ['data' => ['type' => 'fk-teams', 'id' => '2', 'relationships' => ['members' => ['data' => [['type' => 'fk-members', 'id' => '4'], ['type' => 'fk-members', 'id' => '3']]]]]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame(1, $stored);
        self::assertSame(2, $this->teamOfMemberThree());
    }

    #[Test]
    #[Group('spec:crud-updating-relationships')]
    public function theRelationshipEndpointStoresAMoveAnotherPersisterWrites(): void
    {
        $response = $this->handle('https://example.test/fk-teams/2/relationships/members', 'PATCH', ['data' => [['type' => 'fk-members', 'id' => '4'], ['type' => 'fk-members', 'id' => '3']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame(2, $this->teamOfMemberThree());
    }

    private function teamOfMemberThree(): ?int
    {
        $team = $this->entityManager()->getConnection()->fetchOne('SELECT team_id FROM fk_member WHERE id = 3');

        return \is_numeric($team) ? (int) $team : null;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
