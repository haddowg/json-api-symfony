<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\DataProvider\DataProviderRegistry;
use haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\FederatedQueryCountingDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\Federation\RecordingOwnersTransport;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A local include tree runs the same queries, in the same order, and renders the same
 * document whether or not a provider that defers its reads is registered. The
 * {@see FederatedQueryCountingDoctrineKernel} serves the Doctrine article graph alone in
 * its `test` environment, and with remote types registered in `federated`.
 */
#[Group('spec:fetching-includes')]
final class DoctrineLocalIncludesUnderFederationTest extends JsonApiFunctionalTestCase
{
    use SeedsDoctrineRelationships;

    private const string BASE_URI = 'https://example.test';

    protected static function getKernelClass(): string
    {
        return FederatedQueryCountingDoctrineKernel::class;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function includeTrees(): iterable
    {
        yield 'a to-one' => ['/articles?include=author'];
        yield 'a to-many' => ['/articles?include=comments'];
        yield 'several relations' => ['/articles?include=author,comments,editors,pinnedComments'];
        yield 'a paged to-many' => ['/articles?include=editors,pagedComments'];
        yield 'two levels' => ['/articleComments?include=article.comments,article.author'];
        yield 'linkage alone' => ['/articles'];
        yield 'one resource' => ['/articles/1?include=author,comments'];
    }

    #[Test]
    #[DataProvider('includeTrees')]
    public function aLocalTreeRunsTheSameQueriesAndRendersTheSameDocument(string $path): void
    {
        [$plainStatus, $plainBody, $plainQueries] = $this->capture($path);
        self::assertSame(200, $plainStatus, $plainBody);
        self::assertFalse($this->registry()->hasDeferringProvider());

        static::ensureKernelShutdown();
        static::bootKernel(['environment' => 'federated', 'debug' => false]);
        $this->afterBoot();
        self::assertTrue($this->registry()->hasDeferringProvider(), 'the federated kernel registers the remote provider');

        [$federatedStatus, $federatedBody, $federatedQueries] = $this->capture($path);

        self::assertSame($plainStatus, $federatedStatus);
        self::assertSame($plainQueries, $federatedQueries);
        self::assertSame($plainBody, $federatedBody);
        $transport = static::getContainer()->get(RecordingOwnersTransport::class);
        self::assertInstanceOf(RecordingOwnersTransport::class, $transport);
        self::assertSame(0, $transport->calls);
    }

    /**
     * @return array{int, string, list<string>}
     */
    private function capture(string $path): array
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);
        $logger->reset();

        $response = $this->handle(self::BASE_URI . $path);

        return [$response->getStatusCode(), (string) $response->getContent(), $logger->statements()];
    }

    private function registry(): DataProviderRegistry
    {
        $registry = static::getContainer()->get(DataProviderRegistry::class);
        self::assertInstanceOf(DataProviderRegistry::class, $registry);

        return $registry;
    }
}
