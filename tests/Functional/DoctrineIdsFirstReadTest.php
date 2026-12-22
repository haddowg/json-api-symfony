<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApiBundle\Action\ActionDescriptor;
use haddowg\JsonApiBundle\Action\ActionInput;
use haddowg\JsonApiBundle\Action\ActionScope;
use haddowg\JsonApiBundle\DataProvider\CollectionCriteria;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineDataProvider;
use haddowg\JsonApiBundle\DataProvider\Doctrine\ExtensionPhase;
use haddowg\JsonApiBundle\DataProvider\Doctrine\QueryPurpose;
use haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\ArticleCommentsFetchJoinExtension;
use haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\ArticleEntity;
use haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\CommentFeaturedArticleFetchJoinExtension;
use haddowg\JsonApiBundle\Tests\Functional\App\Doctrine\QueryCountingDoctrineKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\QueryCountingLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A Doctrine list read picks its rows with a query selecting only their ids and the
 * values the order needs, then loads those rows by id, so the database never sorts
 * whole rows. Every read path is checked at the SQL it runs: a collection page, a
 * related page, a windowed include, an unpaged list and a collection action's batches.
 */
final class DoctrineIdsFirstReadTest extends JsonApiFunctionalTestCase
{
    use IdsFirstStatements;
    use SeedsDoctrineRelationships;

    private const string BASE_URI = 'https://example.test';

    protected static function getKernelClass(): string
    {
        return QueryCountingDoctrineKernel::class;
    }

    protected function tearDown(): void
    {
        ArticleCommentsFetchJoinExtension::$enabled = false;
        ArticleCommentsFetchJoinExtension::$orderByComment = false;
        ArticleCommentsFetchJoinExtension::$goneOnLoad = null;
        ArticleCommentsFetchJoinExtension::$seen = [];
        CommentFeaturedArticleFetchJoinExtension::$enabled = false;
        CommentFeaturedArticleFetchJoinExtension::$seen = [];

        parent::tearDown();
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aCollectionPageSelectsOnlyIdsThenLoadsItsRows(): void
    {
        $statements = $this->statementsOf('/articles?sort=-title&page[size]=2');

        $articles = $this->selectsFrom($statements, 'article');
        self::assertCount(2, $articles, \implode("\n", $statements));
        self::assertSame(['id'], $this->selectedColumns($articles[0], 'article'), $articles[0]);
        self::assertStringContainsString('ORDER BY', $articles[0]);
        self::assertStringContainsString(' IN (', $articles[1]);
        self::assertContains('title', $this->selectedColumns($articles[1], 'article'), 'the load reads the whole row');
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aSortedPageBreaksItsTiesById(): void
    {
        $articles = $this->selectsFrom($this->statementsOf('/articles?sort=-category&page[size]=2'), 'article');
        self::assertMatchesRegularExpression('/ORDER BY CASE WHEN a0_\.category IS NULL THEN 1 ELSE 0 END DESC, a0_\.category DESC, a0_\.id ASC LIMIT 3$/', $articles[0]);

        $articles = $this->selectsFrom($this->statementsOf('/articles?page[size]=2'), 'article');
        self::assertMatchesRegularExpression('/ORDER BY a0_\.id ASC LIMIT 3$/', $articles[0]);
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    public function aRelatedPageSelectsOnlyIdsThenLoadsItsRows(): void
    {
        $statements = $this->statementsOf('/articles/1/comments?page[size]=1');

        $comments = $this->selectsFrom($statements, 'comment');
        self::assertCount(2, $comments, \implode("\n", $statements));
        self::assertSame(['id'], $this->selectedColumns($comments[0], 'comment'), $comments[0]);
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aWindowedIncludeWindowsTheIdsThenLoadsTheRows(): void
    {
        $statements = $this->statementsOf('/articles?include=comments');

        $comments = $this->selectsFrom($statements, 'comment');
        self::assertCount(2, $comments, \implode("\n", $statements));
        self::assertStringContainsString('ROW_NUMBER()', $comments[0]);
        // The window reads the related id and the parent key, never the body.
        self::assertSame(['article_id', 'id'], $this->selectedColumns($this->innermost($comments[0]), 'comment'), $comments[0]);
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function anUnpagedListSelectsEveryIdThenLoadsTheRows(): void
    {
        $statements = $this->statementsOf('/unpaginatedArticles');

        $articles = $this->selectsFrom($statements, 'article');
        self::assertCount(2, $articles, \implode("\n", $statements));
        self::assertSame(['id'], $this->selectedColumns($articles[0], 'article'), $articles[0]);
        self::assertStringNotContainsString('LIMIT', $articles[0]);
    }

    #[Test]
    public function aCollectionActionReadsEachBatchsIdsThenLoadsItsRows(): void
    {
        $provider = static::getContainer()->get(DoctrineDataProvider::class);
        self::assertInstanceOf(DoctrineDataProvider::class, $provider);
        $logger = $this->logger();
        $logger->reset();

        $ids = [];
        $criteria = new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []));
        foreach ($provider->eachFiltered('articles', $criteria, $this->action(), 2) as $article) {
            self::assertInstanceOf(ArticleEntity::class, $article);
            $ids[] = $article->id;
        }

        self::assertSame([1, 2, 3, 4, 5], $ids);
        $articles = $this->selectsFrom($logger->statements(), 'article');
        // Three batches of ids, each followed by the load of its rows.
        self::assertCount(6, $articles, \implode("\n", $articles));
        foreach ([0, 2, 4] as $index) {
            self::assertSame(['id'], $this->selectedColumns($articles[$index], 'article'), $articles[$index]);
            self::assertStringContainsString('LIMIT 2', $articles[$index]);
        }
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aToManyFetchJoinStillFillsEveryPage(): void
    {
        ArticleCommentsFetchJoinExtension::$enabled = true;

        // Articles 1 and 3 have two comments each, so the joined rows repeat them; a
        // page counts articles, not joined rows.
        $first = $this->decode($this->handle(self::BASE_URI . '/articles?page[size]=2'));
        self::assertSame(['1', '2'], $this->idsOf($first));
        self::assertIsString($this->nextLink($first), 'a further page exists');

        $second = $this->decode($this->handle(self::BASE_URI . '/articles?page[size]=2&page[number]=2'));
        self::assertSame(['3', '4'], $this->idsOf($second));

        $statements = $this->statementsOf('/articles?page[size]=2');
        $articles = $this->selectsFrom($statements, 'article');
        self::assertStringStartsWith('SELECT DISTINCT', \ltrim($articles[0]));
        self::assertSame(['id'], $this->selectedColumns($articles[0], 'article'), $articles[0]);
        // The load fetch-joins the comments, so rendering them reads nothing more.
        self::assertStringContainsString('LEFT JOIN comment', $articles[1]);
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function anIdTheIdsQueryRepeatsIsKeptOnceAndThePageComesBackShort(): void
    {
        ArticleCommentsFetchJoinExtension::$enabled = true;
        ArticleCommentsFetchJoinExtension::$orderByComment = true;

        // Ordered by each article's comments, article 1 takes two rows of the five the
        // ids query reads for a page of four: articles 4 and 5 (no comment), then 1, 1, 2.
        $document = $this->decode($this->handle(self::BASE_URI . '/articles?page[size]=4'));

        self::assertSame(['4', '5', '1'], $this->idsOf($document));
        self::assertIsString($this->nextLink($document), 'the fifth row proves a further page');
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aRowGoneBeforeItsLoadShortensThePageButKeepsTheNextLink(): void
    {
        ArticleCommentsFetchJoinExtension::$enabled = true;
        ArticleCommentsFetchJoinExtension::$goneOnLoad = 2;

        // The ids query reads 1, 2 and 3 for a page of two; 2 is gone by the load.
        $document = $this->decode($this->handle(self::BASE_URI . '/articles?page[size]=2'));

        self::assertSame(['1'], $this->idsOf($document));
        self::assertIsString($this->nextLink($document), 'the third id the ids query read proves a further page');
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aFetchJoinUnderTheRelatedPurposePreloadsAnInverseForeignKeyInclude(): void
    {
        CommentFeaturedArticleFetchJoinExtension::$enabled = true;

        $statements = $this->statementsOf('/articles?include=comments');

        $comments = $this->selectsFrom($statements, 'comment');
        self::assertCount(2, $comments, \implode("\n", $statements));
        // The window picks the ids; the load reports the same purpose and fetch-joins.
        self::assertStringContainsString('ROW_NUMBER()', $comments[0]);
        self::assertStringContainsString('LEFT JOIN article', $comments[1]);
        self::assertContains([QueryPurpose::FetchRelatedCollection, ExtensionPhase::Ids], CommentFeaturedArticleFetchJoinExtension::$seen);
        self::assertContains([QueryPurpose::FetchRelatedCollection, ExtensionPhase::Load], CommentFeaturedArticleFetchJoinExtension::$seen);
        self::assertNotContains([QueryPurpose::IncludeHydration, ExtensionPhase::Load], CommentFeaturedArticleFetchJoinExtension::$seen);
    }

    #[Test]
    public function theExtensionsLearnWhichQueryTheyBuild(): void
    {
        ArticleCommentsFetchJoinExtension::$enabled = true;

        $this->handle(self::BASE_URI . '/articles?page[size]=2');
        self::assertSame(
            [[QueryPurpose::FetchCollection, ExtensionPhase::Ids], [QueryPurpose::FetchCollection, ExtensionPhase::Load]],
            ArticleCommentsFetchJoinExtension::$seen,
        );

        ArticleCommentsFetchJoinExtension::$seen = [];
        $this->handle(self::BASE_URI . '/articles/1');
        self::assertSame([[QueryPurpose::FetchOne, ExtensionPhase::Combined]], ArticleCommentsFetchJoinExtension::$seen);
    }

    /**
     * The SQL `$path` runs.
     *
     * @return list<string>
     */
    private function statementsOf(string $path): array
    {
        $logger = $this->logger();
        $logger->reset();

        $response = $this->handle(self::BASE_URI . $path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $logger->statements();
    }

    private function logger(): QueryCountingLogger
    {
        $logger = static::getContainer()->get(QueryCountingLogger::class);
        self::assertInstanceOf(QueryCountingLogger::class, $logger);

        return $logger;
    }

    private function action(): ActionDescriptor
    {
        return new ActionDescriptor(
            type: 'articles',
            path: 'archive',
            methods: ['POST'],
            scope: ActionScope::Collection,
            input: ActionInput::None,
            inputType: 'articles',
            outputType: 'articles',
            responds: [['kind' => 'meta']],
            security: null,
            handlerServiceId: 'app.archive',
            server: 'default',
        );
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function idsOf(array $document): array
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);

        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertIsString($resource['id'] ?? null);
            $ids[] = $resource['id'];
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $document
     */
    private function nextLink(array $document): mixed
    {
        $links = $document['links'] ?? null;
        self::assertIsArray($links);
        $next = $links['next'] ?? null;

        return \is_array($next) ? ($next['href'] ?? null) : $next;
    }
}
