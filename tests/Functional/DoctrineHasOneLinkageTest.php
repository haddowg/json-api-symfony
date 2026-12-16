<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad\HasOneLoadTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad\HoAccount;
use haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad\HoProfile;
use haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad\HoSettings;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A `HasOne` renders its identifier when its target is loaded and links only when it
 * is not. On the inverse side of a one-to-one Doctrine loads the target as it hydrates
 * the parent, so that side always renders. On the owning side the parent holds a proxy
 * until something reads the target, so that side renders links only until it is included,
 * declared `withData()`, written, or loaded by something else. Doctrine-only.
 */
#[Group('spec:fetching-relationships')]
final class DoctrineHasOneLinkageTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return HasOneLoadTestKernel::class;
    }

    /**
     * Six accounts, each with its own settings. Accounts 3 and 6 have no profile.
     */
    protected function afterBoot(): void
    {
        $entityManager = $this->entityManager();
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        for ($id = 1; $id <= 6; ++$id) {
            $account = new HoAccount($id, 'account ' . $id);
            $account->settings = new HoSettings($id, 'dark');
            $entityManager->persist($account->settings);
            $entityManager->persist($account);
            if ($id % 3 !== 0) {
                $entityManager->persist(new HoProfile($id, $account, 'bio ' . $id));
            }
        }
        $entityManager->persist(new HoSettings(9, 'spare'));
        $entityManager->flush();
        $entityManager->clear();
    }

    #[Test]
    public function theInverseSideRendersTheTargetDoctrineLoadedWithItsParent(): void
    {
        foreach ($this->fetch('/ho-accounts') as $account) {
            $id = $account['id'] ?? null;
            self::assertIsString($id);
            $profile = $this->relationship($account, 'profile');

            self::assertArrayHasKey('data', $profile);
            self::assertSame(\in_array($id, ['3', '6'], true) ? null : ['type' => 'ho-profiles', 'id' => $id], $profile['data']);
        }
    }

    #[Test]
    public function doctrineLoadsTheInverseSideWhetherOrNotItRenders(): void
    {
        $rendered = $this->profileReads('/ho-accounts');
        $left = $this->profileReads('/ho-accounts?fields[ho-accounts]=name');

        // One per account, as each is hydrated, with nothing the document asks for.
        self::assertCount(6, $left, \implode("\n", $left));
        self::assertSame($left, $rendered);
    }

    #[Test]
    public function theOwningSideRendersLinksOnlyUntilItsTargetIsLoaded(): void
    {
        foreach ([...$this->fetch('/ho-accounts'), ...$this->fetch('/ho-accounts/1')] as $account) {
            self::assertArrayNotHasKey('data', $this->relationship($account, 'settings'));
        }
    }

    #[Test]
    public function theOwningSideRendersWhenIncludedOrDeclaredWithData(): void
    {
        foreach ($this->fetch('/ho-accounts?fields[ho-accounts]=settings&include=settings') as $account) {
            self::assertSame(['type' => 'ho-settings', 'id' => $account['id'] ?? null], $this->relationship($account, 'settings')['data'] ?? null);
        }
        foreach ($this->fetch('/ho-accounts?fields[ho-accounts]=shownSettings') as $account) {
            self::assertSame(['type' => 'ho-settings', 'id' => $account['id'] ?? null], $this->relationship($account, 'shownSettings')['data'] ?? null);
        }
    }

    #[Test]
    public function theOwningSideRendersATargetSomethingElseLoaded(): void
    {
        // Including the same association under another name loads the settings.
        foreach ($this->fetch('/ho-accounts?include=shownSettings') as $account) {
            self::assertSame(['type' => 'ho-settings', 'id' => $account['id'] ?? null], $this->relationship($account, 'settings')['data'] ?? null);
        }
    }

    #[Test]
    #[Group('spec:crud')]
    public function aWriteThatSetsTheOwningSideRendersIt(): void
    {
        $response = $this->handle('/ho-accounts/3', 'PATCH', ['data' => [
            'type' => 'ho-accounts',
            'id' => '3',
            'relationships' => ['settings' => ['data' => ['type' => 'ho-settings', 'id' => '9']]],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $account = $this->decode($response)['data'] ?? null;
        self::assertIsArray($account);
        self::assertSame(['type' => 'ho-settings', 'id' => '9'], $this->relationship($account, 'settings')['data'] ?? null);

        $this->entityManager()->clear();
        self::assertArrayNotHasKey('data', $this->relationship($this->fetch('/ho-accounts/3')[0], 'settings'));
    }

    /**
     * The primary resources at `$path`.
     *
     * @return list<array<array-key, mixed>>
     */
    private function fetch(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);

        $resources = [];
        foreach (\array_is_list($data) ? $data : [$data] as $resource) {
            self::assertIsArray($resource);
            $resources[] = $resource;
        }
        self::assertNotSame([], $resources);

        return $resources;
    }

    /**
     * @param array<array-key, mixed> $resource
     *
     * @return array<array-key, mixed>
     */
    private function relationship(array $resource, string $name): array
    {
        $relationships = $resource['relationships'] ?? null;
        self::assertIsArray($relationships);
        $relationship = $relationships[$name] ?? null;
        self::assertIsArray($relationship);
        self::assertArrayHasKey('links', $relationship);

        return $relationship;
    }

    /**
     * The statements that read the profiles' table for the read of `$path`.
     *
     * @return list<string>
     */
    private function profileReads(string $path): array
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $this->entityManager()->clear();
        $logger->reset();
        $this->fetch($path);

        return \array_values(\array_filter($logger->statements(), static fn(string $sql): bool => \str_contains($sql, 'ho_profile')));
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
