<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcEntry;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcParent;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcScenario;
use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\Doctrine\BcDoctrineTestKernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see BeforeCommitValidationConformanceTestCase} on Doctrine over SQLite, where a check
 * queries the database and so sees only what the request flushed, and where a failed check
 * leaves no transaction open.
 */
final class DoctrineBeforeCommitValidationTest extends BeforeCommitValidationConformanceTestCase
{
    protected static function getKernelClass(): string
    {
        return BcDoctrineTestKernel::class;
    }

    protected function afterBoot(): void
    {
        BcScenario::reset();
        $entityManager = $this->entityManager();
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $parents = [];
        foreach (['alpha', 'beta', 'gamma'] as $name) {
            $parent = new BcParent();
            $parent->name = $name;
            $entityManager->persist($parent);
            $parents[] = $parent;
        }
        foreach ([['main', 'a', 0], ['side', 'b', 0], ['main', 'c', 1]] as [$kind, $label, $parent]) {
            $entry = new BcEntry();
            $entry->kind = $kind;
            $entry->label = $label;
            $entry->parent = $parents[$parent];
            $entityManager->persist($entry);
        }

        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function aFailedCheckLeavesNoTransactionOpen(): void
    {
        self::assertSame(422, $this->handle('/bcEntries/1', 'DELETE')->getStatusCode());
        self::assertSame(0, $this->entityManager()->getConnection()->getTransactionNestingLevel());

        $batch = $this->atomic([['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => $this->entry(id: '1', kind: 'side')['data']]]);
        self::assertSame(422, $batch->getStatusCode());
        self::assertSame(0, $this->entityManager()->getConnection()->getTransactionNestingLevel());
    }

    #[Test]
    public function aCheckSeesWhatABeforeHookLeftUnflushed(): void
    {
        // The relationship write flushes before its commit hook, so a change made there is
        // only in the unit of work until the checks flush it.
        $entityManager = $this->entityManager();
        $listener = static function (\haddowg\JsonApiBundle\Event\BeforeRelationshipCommitEvent $event): void {
            \assert($event->parent instanceof BcEntry);
            $event->parent->kind = 'side';
        };
        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof \Symfony\Component\EventDispatcher\EventDispatcherInterface);
        $dispatcher->addListener(\haddowg\JsonApiBundle\Event\BeforeRelationshipCommitEvent::class, $listener);

        $response = $this->handle('/bcEntries/3/relationships/parent', 'PATCH', ['data' => ['type' => 'bcParents', 'id' => '1']]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        // Beta lost its main entry, and alpha gained only a side one.
        self::assertSame(['beta', 'alpha'], BcScenario::$checked);
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);
        self::assertCount(1, $errors);
        $entityManager->clear();
    }

    protected function detachPersistedState(): void
    {
        if ($this->entityManager()->isOpen()) {
            $this->entityManager()->clear();
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
