<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * `WhereMatches` toggles and `WhereColumn` comparisons over the leads of
 * {@see \haddowg\JsonApiBundle\Tests\Functional\App\Through\ThroughFixtures}, with
 * identical assertions on both providers. Each lead's revision and published revision
 * run 1:(2, 2), 2:(3, 1), 3:(1, null), 4:(null, null), 5:(4, 5), 6:(0, 0). The owner
 * Shadow, of lead 3's campaign, is hidden by its type's scope.
 */
abstract class WhereMatchesConformanceTestCase extends JsonApiFunctionalTestCase
{
    private const array ALL = ['1', '2', '3', '4', '5', '6'];

    /**
     * Each toggle's leads for `true`.
     */
    private const array TOGGLES = [
        'orphaned' => ['5'],
        // A null on either side leaves the comparison unknown, so leads 3 and 4 fall under false.
        'changed' => ['2', '5'],
        'archivedParent' => ['3'],
        // Lead 3's owner is hidden, so it falls under false.
        'ownerVisible' => ['1', '2', '4'],
        'namedAfterOwner' => ['1', '2', '4'],
        'springOrOrphan' => ['1', '5'],
    ];

    /**
     * The kernel class with a static `$broken` declaration selector.
     *
     * @return class-string<\Symfony\Component\HttpKernel\Kernel>
     */
    abstract protected static function brokenKernel(): string;

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function trueKeepsTheRowsEveryChildMatchesAndFalseEveryOther(): void
    {
        foreach (self::TOGGLES as $key => $matching) {
            self::assertSame($matching, $this->leadIds('filter[' . $key . ']=true'), $key . '=true');
            self::assertSame(\array_values(\array_diff(self::ALL, $matching)), $this->leadIds('filter[' . $key . ']=false'), $key . '=false');
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function theBooleanVocabularyReadsEitherValue(): void
    {
        self::assertSame(['5'], $this->leadIds('filter[orphaned]=1'));
        self::assertSame(['1', '2', '3', '4', '6'], $this->leadIds('filter[orphaned]=no'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aValueThatIsNotOneBooleanIsABadRequest(): void
    {
        foreach (['filter[orphaned]=maybe', 'filter[orphaned]=true,false', 'filter[orphaned][]=true'] as $query) {
            $response = $this->handle('/thrLeads?' . $query);
            self::assertSame(400, $response->getStatusCode(), $query . ': ' . $response->getContent());
            $errors = $this->decode($response)['errors'] ?? null;
            self::assertIsArray($errors);
            $error = $errors[0] ?? null;
            self::assertIsArray($error);
            self::assertSame(['parameter' => 'filter[orphaned]'], $error['source'] ?? null, $query);
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aToggleInsideAGroupReadsTheGroupsValueAndNamesItsKey(): void
    {
        self::assertSame(['5'], $this->leadIds('filter[orphanedOr]=true'));
        self::assertSame(['1', '2', '3', '4', '6'], $this->leadIds('filter[orphanedOr]=false'));

        $response = $this->handle('/thrLeads?filter[orphanedOr]=maybe');
        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);
        $error = $errors[0] ?? null;
        self::assertIsArray($error);
        self::assertSame(['parameter' => 'filter[orphanedOr]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aToggleCombinesWithOtherFilters(): void
    {
        self::assertSame(['2'], $this->leadIds('filter[changed]=true&filter[ownerVisible]=true'));
        self::assertSame(['1', '4'], $this->leadIds('filter[changed]=false&filter[ownerVisible]=true'));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aColumnComparisonIsPresenceTriggered(): void
    {
        self::assertSame(['2', '5'], $this->leadIds('filter[unpublished]=anything'));
        self::assertSame(['2', '5'], $this->leadIds('filter[unpublished]='));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aColumnComparedThroughAPathMatchesOnlyRowsTheScopeAdmits(): void
    {
        self::assertSame(['1', '2', '4'], $this->leadIds('filter[afterOwner]'));
        // Only Hedy sorts before her owner, Shadow, whom the scope hides.
        self::assertSame([], $this->leadIds('filter[beforeOwner]'));
    }

    #[Test]
    public function aColumnComparedThroughAToManyFailsTheWarmUp(): void
    {
        static::ensureKernelShutdown();
        $kernelClass = static::brokenKernel();
        $kernelClass::$broken = 'toManyColumn';

        try {
            $kernel = new $kernelClass('test', false);
            (new \Symfony\Component\Filesystem\Filesystem())->remove($kernel->getCacheDir());

            try {
                KernelTestCase::bootKernel(['debug' => false]);
                self::fail('the warm-up should refuse a WhereColumn through a to-many');
            } catch (\LogicException $e) {
                self::assertStringContainsString('type "thrBroken"', $e->getMessage());
                self::assertStringContainsString('crosses a to-many relation', $e->getMessage());
            }
        } finally {
            $kernelClass::$broken = null;
            static::ensureKernelShutdown();
        }
    }

    /**
     * @return list<string>
     */
    protected function leadIds(string $query): array
    {
        $response = $this->handle('/thrLeads?' . $query);
        self::assertSame(200, $response->getStatusCode(), $query . ': ' . $response->getContent());
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);

        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertIsString($resource['id'] ?? null);
            $ids[] = $resource['id'];
        }
        \sort($ids);

        return $ids;
    }
}
