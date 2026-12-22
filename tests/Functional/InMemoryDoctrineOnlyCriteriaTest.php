<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Server\ServableResourceWarmer;
use haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql\KeysetDqlInMemoryTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\CollectingLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A type the in-memory provider serves that declares a Doctrine-only sort and filter: the
 * warm-up warns about each, naming it and the type, and a request using one is a `500`,
 * since no in-memory code can run a query fragment.
 */
final class InMemoryDoctrineOnlyCriteriaTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return KeysetDqlInMemoryTestKernel::class;
    }

    protected function setUp(): void
    {
        KeysetDqlInMemoryTestKernel::$variant = 'queryOrdered';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        static::ensureKernelShutdown();
        KeysetDqlInMemoryTestKernel::$variant = 'keyed';
    }

    #[Test]
    public function theWarmUpWarnsAboutEachDoctrineOnlyFilterAndSort(): void
    {
        $logger = static::getContainer()->get('logger');
        self::assertInstanceOf(CollectingLogger::class, $logger);

        $warmer = static::getContainer()->get(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);
        $logger->reset();

        $warmer->warmUp(\sys_get_temp_dir());

        $warnings = \implode("\n", $logger->messages('warning'));
        self::assertStringContainsString('The sort "points" (' . \haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql\QueryTeamSort::class . ') of type "teams" runs only on the Doctrine provider, but type "teams" is served by ', $warnings);
        self::assertStringContainsString('The filter "named" (' . \haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql\SelfAppliedTeamFilter::class . ') of type "teams" runs only on the Doctrine provider', $warnings);
        self::assertStringContainsString('The filter "noted" (' . \haddowg\JsonApiBundle\Tests\Functional\App\KeysetDql\PivotSelfAppliedFilter::class . ') of relation "rivals" on type "teams" runs only on the Doctrine provider, but its link rows are filtered and sorted in memory', $warnings);
        self::assertSame(5, \substr_count($warnings, 'runs only on the Doctrine provider'), $warnings);
    }

    #[Test]
    #[Group('spec:errors')]
    public function aRequestUsingADoctrineOnlySortIsAServerError(): void
    {
        $response = $this->handle('/teams?sort=points');

        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('UNSUPPORTED_SORT', $this->code($response));
    }

    #[Test]
    #[Group('spec:errors')]
    public function aRequestUsingADoctrineOnlyFilterIsAServerError(): void
    {
        $response = $this->handle('/teams?filter[named]=Alpha');

        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('UNSUPPORTED_FILTER', $this->code($response));
    }

    private function code(\Symfony\Component\HttpFoundation\Response $response): mixed
    {
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);
        $error = $errors[0] ?? null;
        self::assertIsArray($error);

        return $error['code'] ?? null;
    }
}
