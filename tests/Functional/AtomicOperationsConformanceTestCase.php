<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The acceptance suite for the JSON:API Atomic Operations extension: a real
 * `POST /operations` batch runs end-to-end on BOTH providers (the in-memory witness
 * and the Doctrine-sqlite kernel), all-or-nothing, with local-id (`lid`)
 * cross-references — each subclass differing only in the kernel it names.
 *
 * The fixtures are the shared `articles`/`authors`/`comments` relationship graph
 * (article 1 → author 1, comments [1,2]; 5 articles, 2 authors, 5 comments seeded),
 * so a batch can create a resource and reference it by `lid` in a `ref` and/or in
 * relationship linkage, and a forced failure proves nothing committed.
 *
 * @see https://jsonapi.org/ext/atomic/
 */
abstract class AtomicOperationsConformanceTestCase extends JsonApiFunctionalTestCase
{
    protected const string ATOMIC_MEDIA_TYPE = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchCreatesAResourceAndALaterOperationReferencesItByLid(): void
    {
        // Op 0: create an author with lid "newAuthor".
        // Op 1: create an article that references that author by {type, lid} in its
        // relationship linkage, AND a `ref` is not needed for a create.
        $response = $this->atomic([
            [
                'op' => 'add',
                'data' => [
                    'type' => 'authors',
                    'lid' => 'newAuthor',
                    'attributes' => ['name' => 'Margaret Hamilton'],
                ],
            ],
            [
                'op' => 'add',
                'data' => [
                    'type' => 'articles',
                    'attributes' => ['title' => 'Apollo guidance', 'body' => 'On the moon.', 'category' => 'news'],
                    'relationships' => [
                        'author' => ['data' => ['type' => 'authors', 'lid' => 'newAuthor']],
                    ],
                ],
            ],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        // The response Content-Type advertises the atomic extension.
        self::assertStringContainsString('ext="https://jsonapi.org/ext/atomic"', (string) $response->headers->get('Content-Type'));

        $results = $this->results($response);
        self::assertCount(2, $results);

        // Result 0: the created author with its real, store-assigned id (3 — past the
        // two seeded authors).
        $author = $results[0]['data'] ?? null;
        self::assertIsArray($author);
        self::assertSame('authors', $author['type'] ?? null);
        $authorId = $author['id'] ?? null;
        self::assertSame('3', $authorId);

        // Result 1: the created article, whose `author` linkage resolved the lid to
        // the new author's real id.
        $article = $results[1]['data'] ?? null;
        self::assertIsArray($article);
        self::assertSame('articles', $article['type'] ?? null);
        $articleId = $article['id'] ?? null;
        self::assertIsString($articleId);

        // Both committed: a follow-up read returns the new article wired to the new author.
        self::assertSame(
            ['type' => 'authors', 'id' => $authorId],
            $this->linkageOf('/articles/' . $articleId . '/relationships/author'),
        );
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchReferencesACreatedResourceByLidInARef(): void
    {
        // Op 0: create an article with lid "draft".
        // Op 1: update that article BY its lid, in the `ref` and its resource object.
        $response = $this->atomic([
            [
                'op' => 'add',
                'data' => [
                    'type' => 'articles',
                    'lid' => 'draft',
                    'attributes' => ['title' => 'Draft title', 'body' => 'WIP.', 'category' => 'guide'],
                ],
            ],
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'lid' => 'draft'],
                'data' => [
                    'type' => 'articles',
                    'lid' => 'draft',
                    'attributes' => ['title' => 'Final title'],
                ],
            ],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $results = $this->results($response);
        self::assertCount(2, $results);

        $created = $results[0]['data'] ?? null;
        self::assertIsArray($created);
        $id = $created['id'] ?? null;
        self::assertIsString($id);

        // The update resolved the lid in the `ref` and applied the new title.
        $updated = $results[1]['data'] ?? null;
        self::assertIsArray($updated);
        self::assertSame($id, $updated['id'] ?? null);
        self::assertSame('Final title', $this->member($updated, 'attributes', 'title'));

        // Persisted: the re-read article carries the final title.
        self::assertSame('Final title', $this->attributesOf($this->handle('/articles/' . $id))['title'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchMixesAddUpdateAndRemoveInOrder(): void
    {
        $response = $this->atomic([
            [
                'op' => 'add',
                'data' => [
                    'type' => 'authors',
                    'attributes' => ['name' => 'Katherine Johnson'],
                ],
            ],
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1'],
                'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Edited in a batch']],
            ],
            [
                'op' => 'remove',
                'ref' => ['type' => 'articles', 'id' => '2'],
            ],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $results = $this->results($response);
        self::assertCount(3, $results);

        // The add returns the created author; the update returns the edited article;
        // the remove returns an empty result object.
        self::assertSame('authors', $this->member($results[0], 'data', 'type'));
        self::assertSame('Edited in a batch', $this->member($results[1], 'data', 'attributes', 'title'));
        self::assertSame([], $results[2]);

        // Pin the wire JSON type: the remove's empty result must serialize as the
        // result object `{}`, not the JSON array `[]` an associative decode collapses
        // it to. The batch ends `...},{}]`, so the trailing `{}` is unambiguous.
        self::assertStringEndsWith('{}]', $this->resultsLiteral($response));

        // All three committed.
        self::assertSame('Edited in a batch', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
        self::assertSame(404, $this->handle('/articles/2')->getStatusCode());
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRemoveOfAResourceCreatedEarlierInTheSameBatch(): void
    {
        $response = $this->atomic([
            [
                'op' => 'add',
                'data' => [
                    'type' => 'authors',
                    'lid' => 'temp',
                    'attributes' => ['name' => 'Temporary'],
                ],
            ],
            [
                'op' => 'remove',
                'ref' => ['type' => 'authors', 'lid' => 'temp'],
            ],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $results = $this->results($response);
        self::assertCount(2, $results);

        $id = $this->member($results[0], 'data', 'id');
        self::assertIsString($id);
        self::assertSame([], $results[1]);

        // Created-then-removed in one batch: the author does not exist after.
        self::assertSame(404, $this->handle('/authors/' . $id)->getStatusCode());
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRelationshipOperationLinkageReferencesALid(): void
    {
        // Op 0: create a comment with lid "fresh".
        // Op 1: add it to article 1's `comments` to-many by {type, lid} linkage.
        $response = $this->atomic([
            [
                'op' => 'add',
                'data' => [
                    'type' => 'comments',
                    'lid' => 'fresh',
                    'attributes' => ['body' => 'A fresh comment.'],
                ],
            ],
            [
                'op' => 'add',
                'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'comments'],
                'data' => [
                    ['type' => 'comments', 'lid' => 'fresh'],
                ],
            ],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $results = $this->results($response);
        self::assertCount(2, $results);

        $commentId = $this->member($results[0], 'data', 'id');
        self::assertSame('6', $commentId);

        // The new comment was added to article 1's comments (seeded with 1, 2).
        $ids = $this->identifierIdsOf('/articles/1/relationships/comments');
        self::assertContains('6', $ids);
        self::assertContains('1', $ids);
        self::assertContains('2', $ids);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function linkageToAMissingResourceIs404AndRollsBackTheWholeBatch(): void
    {
        $before = $this->identifierIdsOf('/articles/1/relationships/comments');
        $batches = [
            [['op' => 'add', 'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'comments'], 'data' => [['type' => 'comments', 'id' => '999']]]],
            [['op' => 'update', 'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'author'], 'data' => ['type' => 'authors', 'id' => '999']]],
            [['op' => 'add', 'data' => ['type' => 'articles', 'attributes' => ['title' => 'Orphan', 'body' => 'x'], 'relationships' => ['author' => ['data' => ['type' => 'authors', 'id' => '999']]]]]],
        ];
        foreach ($batches as $index => $operations) {
            $response = $this->atomic([
                [
                    'op' => 'update',
                    'ref' => ['type' => 'articles', 'id' => '1'],
                    'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Should be rolled back']],
                ],
                ...$operations,
            ]);

            self::assertSame(404, $response->getStatusCode(), $index . ': ' . $response->getContent());
            self::assertSame('RESOURCE_NOT_FOUND', $this->member($this->errors($response)[0], 'code'), (string) $index);
        }

        self::assertSame('JSON:API in PHP', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
        self::assertSame($before, $this->identifierIdsOf('/articles/1/relationships/comments'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aLaterFailureRollsBackTheWholeBatch(): void
    {
        // Op 0 succeeds (a valid update of article 1); op 1 targets a missing article,
        // so the WHOLE batch must roll back — op 0's change must not persist.
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1'],
                'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Should be rolled back']],
            ],
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '404'],
                'data' => ['type' => 'articles', 'id' => '404', 'attributes' => ['title' => 'No such article']],
            ],
        ]);

        // A single error document with the failing operation's pointer prefix.
        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());

        $errors = $this->errors($response);
        self::assertNotEmpty($errors);
        self::assertSame('/atomic:operations/1', $this->member($errors[0], 'source', 'pointer'));

        // Nothing committed: article 1 keeps its original title (op 0 rolled back).
        self::assertSame('JSON:API in PHP', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aForwardLidReferenceIs400AtTheOperationPointer(): void
    {
        // Op 0 references a lid that is only registered by op 1 (a forward reference).
        $response = $this->atomic([
            [
                'op' => 'add',
                'data' => [
                    'type' => 'articles',
                    'attributes' => ['title' => 'Early', 'body' => 'b', 'category' => 'news'],
                    'relationships' => [
                        'author' => ['data' => ['type' => 'authors', 'lid' => 'later']],
                    ],
                ],
            ],
            [
                'op' => 'add',
                'data' => ['type' => 'authors', 'lid' => 'later', 'attributes' => ['name' => 'Too late']],
            ],
        ]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $errors = $this->errors($response);
        self::assertSame('LOCAL_ID_NOT_FOUND', $errors[0]['code'] ?? null);
        self::assertSame('/atomic:operations/0', $this->member($errors[0], 'source', 'pointer'));

        // Nothing committed: no third author exists.
        self::assertSame(404, $this->handle('/authors/3')->getStatusCode());
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateWhoseResourceObjectNamesNoIdIs400AtItsData(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'articles', 'id' => '1'], 'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'First']]],
            ['op' => 'update', 'ref' => ['type' => 'articles', 'id' => '1'], 'data' => ['type' => 'articles', 'attributes' => ['title' => 'Second']]],
        ]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $errors = $this->errors($response);
        self::assertSame('RESOURCE_ID_MISSING', $errors[0]['code'] ?? null);
        self::assertSame('/atomic:operations/1/data', $this->member($errors[0], 'source', 'pointer'));

        // The batch rolled back, the first update included.
        self::assertNotSame('First', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aDuplicateLidIs400(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'authors', 'lid' => 'dup', 'attributes' => ['name' => 'One']]],
            ['op' => 'add', 'data' => ['type' => 'authors', 'lid' => 'dup', 'attributes' => ['name' => 'Two']]],
        ]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $errors = $this->errors($response);
        self::assertSame('LOCAL_ID_CONFLICT', $errors[0]['code'] ?? null);
        self::assertSame('/atomic:operations/1', $this->member($errors[0], 'source', 'pointer'));

        // Nothing committed: the first author did not survive the rolled-back batch.
        self::assertSame(404, $this->handle('/authors/3')->getStatusCode());
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anHrefTargetedOperationResolves(): void
    {
        $response = $this->atomic([
            [
                'op' => 'update',
                'href' => '/articles/1',
                'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Updated via href']],
            ],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('Updated via href', $this->member($this->results($response)[0], 'data', 'attributes', 'title'));

        self::assertSame('Updated via href', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateNamingAnotherIdThanItsTargetIs409(): void
    {
        foreach ([['href' => '/articles/1'], ['ref' => ['type' => 'articles', 'id' => '1']]] as $target) {
            $response = $this->atomic([
                ['op' => 'update', ...$target, 'data' => ['type' => 'articles', 'id' => '2', 'attributes' => ['title' => 'Wrong article']]],
            ]);

            self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
            $error = $this->errors($response)[0];
            self::assertSame('RESOURCE_ID_CONFLICT', $error['code'] ?? null);
            self::assertSame(['pointer' => '/atomic:operations/0/data/id'], $error['source'] ?? null);
        }

        self::assertNotSame('Wrong article', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
        self::assertNotSame('Wrong article', $this->attributesOf($this->handle('/articles/2'))['title'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRemoveAtAFilteredCollectionHrefIs400(): void
    {
        $this->assertBadHref(['op' => 'remove', 'href' => '/articles?filter[title]=JSON'], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRemoveAtACollectionHrefIs400(): void
    {
        $this->assertBadHref(['op' => 'remove', 'href' => '/articles'], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateAtACollectionHrefIs400(): void
    {
        $this->assertBadHref(['op' => 'update', 'href' => '/articles', 'data' => ['type' => 'articles', 'id' => '2', 'attributes' => ['title' => 'Nope']]], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anHrefWithAQueryStringIs400(): void
    {
        $this->assertBadHref(['op' => 'remove', 'href' => '/articles/2?include=author'], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anAddAtASingleResourceHrefIs400(): void
    {
        $this->assertBadHref(['op' => 'add', 'href' => '/articles/2', 'data' => ['type' => 'articles', 'attributes' => ['title' => 'Nope']]], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateAtARelatedEndpointHrefIs400(): void
    {
        $this->assertBadHref(['op' => 'update', 'href' => '/articles/2/author', 'data' => ['type' => 'authors', 'id' => '1']], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anHrefMatchingNoRouteIs400(): void
    {
        $this->assertBadHref(['op' => 'remove', 'href' => '/nowhere/2'], 'ATOMIC_HREF_UNRESOLVABLE');
    }

    /**
     * A bad href in the second operation refuses the batch at that href, and the valid
     * first operation is never written.
     *
     * @param array<string, mixed> $operation
     */
    private function assertBadHref(array $operation, string $code): void
    {
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1'],
                'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Never written']],
            ],
            $operation,
        ]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertSame($code, $errors[0]['code'] ?? null);
        self::assertSame('/atomic:operations/1/href', $this->member($errors[0], 'source', 'pointer'));

        self::assertSame('JSON:API in PHP', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
        self::assertSame(200, $this->handle('/articles/2')->getStatusCode());
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anAddAtACollectionHrefCreates(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'href' => '/authors', 'data' => ['type' => 'authors', 'attributes' => ['name' => 'Via href']]],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('Via href', $this->member($this->results($response)[0], 'data', 'attributes', 'name'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anEmptyBatchIs400(): void
    {
        $response = $this->atomic([]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('ATOMIC_OPERATIONS_INVALID', $this->errors($response)[0]['code'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchClearsARelationThatForbidsReplacement(): void
    {
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'lockedAuthor'],
                'data' => null,
            ],
        ]);

        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertNull($this->linkageOf('/articles/1/relationships/author'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRefusalPointsAtTheLinkageInTheOperationItArrivedIn(): void
    {
        // The same bytes the other adapter answers, for a relationship operation and for
        // linkage in a resource operation.
        $relationship = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'lockedAuthor'], 'data' => ['type' => 'authors', 'id' => '2']],
        ]);
        self::assertSame(
            '{"errors":[{"status":"403","code":"FULL_REPLACEMENT_PROHIBITED","title":"Full replacement is prohibited","detail":"Full replacement of relationship \'lockedAuthor\' is prohibited!","source":{"pointer":"\\/atomic:operations\\/0\\/data"}}],"jsonapi":{"version":"1.1","ext":["https:\\/\\/jsonapi.org\\/ext\\/atomic"]}}',
            $relationship->getContent(),
        );
        $resource = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'articles', 'id' => '1'], 'data' => ['type' => 'articles', 'id' => '1', 'relationships' => ['lockedAuthor' => ['data' => ['type' => 'authors', 'id' => '2']]]]],
        ]);
        self::assertSame(
            '{"errors":[{"status":"403","code":"FULL_REPLACEMENT_PROHIBITED","title":"Full replacement is prohibited","detail":"Full replacement of relationship \'lockedAuthor\' is prohibited!","source":{"pointer":"\\/atomic:operations\\/0\\/data\\/relationships\\/lockedAuthor"}}],"jsonapi":{"version":"1.1","ext":["https:\\/\\/jsonapi.org\\/ext\\/atomic"]}}',
            $resource->getContent(),
        );

        $removal = $this->atomic([
            ['op' => 'remove', 'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'lockedComments'], 'data' => [['type' => 'comments', 'id' => '1']]],
        ]);
        self::assertSame('REMOVAL_PROHIBITED', $this->errors($removal)[0]['code'] ?? null);
        self::assertSame('/atomic:operations/0/data', $this->member($this->errors($removal)[0], 'source', 'pointer'));

        $addition = $this->atomic([
            ['op' => 'add', 'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'readOnlyComments'], 'data' => [['type' => 'comments', 'id' => '1']]],
        ]);
        self::assertSame('ADDITION_PROHIBITED', $this->errors($addition)[0]['code'] ?? null);
        self::assertSame('/atomic:operations/0/data', $this->member($this->errors($addition)[0], 'source', 'pointer'));

        $cardinality = $this->atomic([
            ['op' => 'add', 'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'author'], 'data' => [['type' => 'authors', 'id' => '2']]],
        ]);
        self::assertSame('RELATIONSHIP_TYPE_INAPPROPRIATE', $this->errors($cardinality)[0]['code'] ?? null);
        self::assertSame('/atomic:operations/0/data', $this->member($this->errors($cardinality)[0], 'source', 'pointer'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aGuardDeniedOperationRollsBackTheWholeBatch(): void
    {
        // Op 0 succeeds; op 1 replaces a `cannotReplace` relationship (`lockedAuthor`)
        // → 403, so the whole batch rolls back.
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1'],
                'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Rolled back by guard']],
            ],
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'lockedAuthor'],
                'data' => ['type' => 'authors', 'id' => '2'],
            ],
        ]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        // A relationship operation's body is the linkage, so the guard points at `/data`,
        // which the loop prefixes with the failing operation index.
        self::assertSame(
            '/atomic:operations/1/data',
            $this->member($this->errors($response)[0], 'source', 'pointer'),
        );

        // Op 0 rolled back: article 1 keeps its original title.
        self::assertSame('JSON:API in PHP', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRelationshipRollbackRestoresAssociationAndRelatedObjectIdentity(): void
    {
        // The cross-store identity case: a relationship mutation
        // inside a batch, then a FORCED rollback (the next op fails), then assert the
        // association AND the related-object graph are restored to the pre-batch state.
        //
        // Pre-state: article 1 → author 1, comments [1, 2].
        $response = $this->atomic([
            // Replace article 1's author with author 2.
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'author'],
                'data' => ['type' => 'authors', 'id' => '2'],
            ],
            // Replace article 1's comments with [comment 4].
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1', 'relationship' => 'comments'],
                'data' => [['type' => 'comments', 'id' => '4']],
            ],
            // Force a rollback: target a missing article.
            [
                'op' => 'remove',
                'ref' => ['type' => 'articles', 'id' => '404'],
            ],
        ]);

        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());

        // The association is restored: article 1 → author 1, comments [1, 2] — exactly
        // the pre-batch graph. On the in-memory provider this only holds if the
        // cross-store snapshot preserved object identity on restore (the article's
        // author reference points at the LIVE author-1 object in the authors store, and
        // its comments at the live comment objects), so a parent → related read sees the
        // restored graph rather than a severed clone.
        self::assertSame(
            ['type' => 'authors', 'id' => '1'],
            $this->linkageOf('/articles/1/relationships/author'),
        );
        self::assertSame(
            ['1', '2'],
            $this->identifierIdsOf('/articles/1/relationships/comments'),
        );

        // The author and comments themselves are intact (renderable through the related
        // endpoint — the read traverses the restored cross-store object graph).
        $related = $this->fetchDocument('/articles/1/author');
        self::assertSame('authors', $this->member($related, 'data', 'type'));
        self::assertSame('1', $this->member($related, 'data', 'id'));
        self::assertSame('Ada Lovelace', $this->member($related, 'data', 'attributes', 'name'));
    }

    /**
     * @param array<string, mixed> $refused
     */
    #[Test]
    #[Group('spec:atomic')]
    #[TestWith(['not transactional', ['op' => 'add', 'data' => ['type' => 'tags', 'attributes' => ['name' => 'new-tag']]]], 'add of a type whose persister is not transactional')]
    #[TestWith(['not transactional', ['op' => 'update', 'ref' => ['type' => 'tags', 'id' => '1'], 'data' => ['type' => 'tags', 'id' => '1', 'attributes' => ['name' => 'Renamed']]]], 'update of a type whose persister is not transactional')]
    #[TestWith(['not transactional', ['op' => 'update', 'ref' => ['type' => 'tags', 'id' => '1', 'relationship' => 'article'], 'data' => null]], 'relationship update of a type whose persister is not transactional')]
    #[TestWith(['atomic: false', ['op' => 'add', 'data' => ['type' => 'drafts', 'attributes' => ['title' => 'Kept apart']]]], 'add of a type declared atomic: false')]
    #[TestWith(['atomic: false', ['op' => 'remove', 'ref' => ['type' => 'drafts', 'id' => '1']]], 'remove of a type declared atomic: false')]
    public function aBatchNamingATypeItCannotWriteIsRefusedBeforeAnyWrite(string $reason, array $refused): void
    {
        // Op 0 is a valid article update; op 1 names a type a batch may not write, so the
        // whole batch is refused in pre-flight, before op 0 writes anything.
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1'],
                'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Must not persist']],
            ],
            $refused,
        ]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        $error = $this->errors($response)[0] ?? [];
        self::assertSame('ATOMIC_OPERATIONS_NOT_SUPPORTED', $error['code'] ?? null);
        self::assertIsString($error['detail'] ?? null);
        self::assertStringContainsString($reason, $error['detail']);
        self::assertSame('JSON:API in PHP', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchOfTheOtherTypesStillCommits(): void
    {
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1'],
                'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Batched']],
            ],
            ['op' => 'add', 'data' => ['type' => 'authors', 'attributes' => ['name' => 'Grace Hopper']]],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('Batched', $this->attributesOf($this->handle('/articles/1'))['title'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchMayLinkToATypeItCannotWrite(): void
    {
        $draft = $this->handle('/drafts', 'POST', ['data' => ['type' => 'drafts', 'attributes' => ['title' => 'Linked']]]);
        self::assertSame(201, $draft->getStatusCode(), (string) $draft->getContent());
        $draftDocument = \json_decode((string) $draft->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($draftDocument);
        /** @var array<string, mixed> $draftDocument */
        $draftId = $this->member($draftDocument, 'data', 'id');
        self::assertIsString($draftId);

        $response = $this->atomic([[
            'op' => 'add',
            'data' => [
                'type' => 'memos',
                'attributes' => ['title' => 'About the draft'],
                'relationships' => ['draft' => ['data' => ['type' => 'drafts', 'id' => $draftId]]],
            ],
        ]]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $memoId = $this->member($this->results($response)[0] ?? [], 'data', 'id');
        self::assertIsString($memoId);
        self::assertSame(['type' => 'drafts', 'id' => $draftId], $this->linkageOf('/memos/' . $memoId . '/relationships/draft'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aTypeDeclaredAtomicFalseIsStillWrittenOnItsOwn(): void
    {
        $response = $this->handle('/drafts', 'POST', ['data' => ['type' => 'drafts', 'attributes' => ['title' => 'On its own']]]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    }

    #[Test]
    #[Group('spec:openapi')]
    public function theDocumentLeavesTheTypesABatchCannotWriteOutOfTheBatch(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $schemas = $this->member($factory->forServer()->toArray(), 'components', 'schemas');
        self::assertIsArray($schemas);

        foreach (['TagsAtomicAdd', 'TagsAtomicUpdate', 'DraftsAtomicAdd', 'DraftsAtomicUpdate'] as $name) {
            self::assertArrayNotHasKey($name, $schemas);
        }
        self::assertArrayHasKey('ArticlesAtomicAdd', $schemas);

        $mapping = $this->member($schemas, 'AtomicAddOperation', 'properties', 'data', 'discriminator', 'mapping');
        self::assertIsArray($mapping);
        self::assertSame(['articles', 'authors', 'comments', 'memos'], \array_keys($mapping));

        // A remove of either is refused by `ref`; a relationship operation of `tags`, the
        // one with a relation, too.
        $excluded = static fn(string ...$types): array => ['not' => ['anyOf' => \array_map(
            static fn(string $type): array => ['properties' => ['type' => ['type' => 'string', 'const' => $type]], 'required' => ['type']],
            $types,
        )]];
        $remove = $this->member($schemas, 'AtomicRemoveOperation', 'properties', 'ref', 'allOf');
        self::assertIsArray($remove);
        self::assertSame($excluded('tags', 'drafts'), $remove[1]);
        $relationship = $this->member($schemas, 'AtomicRelationshipUpdateOperation', 'properties', 'ref', 'allOf');
        self::assertIsArray($relationship);
        self::assertSame(['not' => ['properties' => ['type' => ['type' => 'string', 'const' => 'tags']], 'required' => ['type']]], $relationship[1]);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anAddOfAnUnknownTypeIs404NotAServerError(): void
    {
        // A batch op targeting a type no data source can write is a client error — there
        // is no routing step inside a batch to 404 it first, so the executor's pre-flight
        // must refuse it cleanly (404), never let the registry's wiring-error throw escape
        // as a 500.
        $response = $this->atomic([
            [
                'op' => 'add',
                'data' => ['type' => 'nonexistent', 'attributes' => ['name' => 'Nobody']],
            ],
        ]);

        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('ATOMIC_TARGET_TYPE_UNKNOWN', $this->errors($response)[0]['code'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateRefOfAnUnknownTypeIs404NotAServerError(): void
    {
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'nope', 'id' => '1'],
                'data' => ['type' => 'nope', 'id' => '1', 'attributes' => ['name' => 'X']],
            ],
        ]);

        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('ATOMIC_TARGET_TYPE_UNKNOWN', $this->errors($response)[0]['code'] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aPlainContentTypeWithoutTheAtomicExtIs415(): void
    {
        // The Atomic Operations endpoint REQUIRES the atomic `ext` media-type parameter
        // on the request `Content-Type`; a plain `application/vnd.api+json` is a
        // 415 (the extension was not applied). The 415 document does NOT advertise the
        // ext — the extension was never successfully negotiated.
        $response = $this->atomic(
            [['op' => 'add', 'data' => ['type' => 'authors', 'attributes' => ['name' => 'Nope']]]],
            contentType: 'application/vnd.api+json',
        );

        self::assertSame(415, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringNotContainsString('ext=', (string) $response->headers->get('Content-Type'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aPlainAcceptWithoutTheAtomicExtIs406(): void
    {
        // The endpoint also REQUIRES the atomic `ext` on `Accept`; a plain
        // `application/vnd.api+json` Accept is a 406. The 406 document does NOT advertise
        // the ext — content negotiation failed, so the extension was not applied.
        $response = $this->atomic(
            [['op' => 'add', 'data' => ['type' => 'authors', 'attributes' => ['name' => 'Nope']]]],
            accept: 'application/vnd.api+json',
        );

        self::assertSame(406, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringNotContainsString('ext=', (string) $response->headers->get('Content-Type'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aSuccessfulBatchAdvertisesTheAtomicExtOnContentType(): void
    {
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '1'],
                'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'With ext']],
            ],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString(
            'ext="https://jsonapi.org/ext/atomic"',
            (string) $response->headers->get('Content-Type'),
        );
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aPreFlightErrorAdvertisesTheAtomicExtOnContentType(): void
    {
        // A pre-flight refusal (an unknown target type → 404) is raised BEFORE the loop,
        // so it renders through the ExceptionListener rather than the AtomicLoop. It must
        // still advertise the atomic ext, as the request named it on both headers.
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'nonexistent', 'attributes' => ['name' => 'Nobody']]],
        ]);

        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(self::ATOMIC_MEDIA_TYPE, $response->headers->get('Content-Type'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aParseErrorAdvertisesTheAtomicExtOnContentType(): void
    {
        // An empty batch is a parse-time 400 raised BEFORE the loop (the parser rejects
        // an empty `atomic:operations`), rendered through the ExceptionListener. The
        // request named the extension, so the error advertises it.
        $response = $this->atomic([]);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(self::ATOMIC_MEDIA_TYPE, $response->headers->get('Content-Type'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anErrorInsideTheBatchDeclaresTheAtomicExt(): void
    {
        $response = $this->atomic([
            [
                'op' => 'update',
                'ref' => ['type' => 'articles', 'id' => '404'],
                'data' => ['type' => 'articles', 'id' => '404', 'attributes' => ['title' => 'No such article']],
            ],
        ]);

        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(self::ATOMIC_MEDIA_TYPE, $response->headers->get('Content-Type'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aValidationErrorDeclaresTheAtomicExtOnlyWhenTheRequestNamedIt(): void
    {
        $operations = [[
            'op' => 'update',
            'ref' => ['type' => 'articles', 'id' => '1'],
            'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Bad param']],
        ]];

        $named = $this->atomic($operations, query: 'bogus=1');
        self::assertSame(400, $named->getStatusCode(), (string) $named->getContent());
        self::assertSame(self::ATOMIC_MEDIA_TYPE, $named->headers->get('Content-Type'));

        // Without the ext the same request fails negotiation before its query is checked.
        $unnamed = $this->atomic($operations, contentType: 'application/vnd.api+json', accept: 'application/vnd.api+json', query: 'bogus=1');
        self::assertSame(415, $unnamed->getStatusCode(), (string) $unnamed->getContent());
        self::assertSame('application/vnd.api+json', $unnamed->headers->get('Content-Type'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aNegotiationFailureNeverDeclaresTheAtomicExtEvenWhenTheOtherHeaderNamedIt(): void
    {
        $operations = [['op' => 'add', 'data' => ['type' => 'authors', 'attributes' => ['name' => 'Nope']]]];

        $unsupported = $this->atomic($operations, contentType: 'application/vnd.api+json');
        self::assertSame(415, $unsupported->getStatusCode(), (string) $unsupported->getContent());
        self::assertSame('application/vnd.api+json', $unsupported->headers->get('Content-Type'));

        $unacceptable = $this->atomic($operations, accept: 'application/vnd.api+json');
        self::assertSame(406, $unacceptable->getStatusCode(), (string) $unacceptable->getContent());
        self::assertSame('application/vnd.api+json', $unacceptable->headers->get('Content-Type'));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function includeAndFieldsQueryParamsAreNeitherHonouredNorRejected(): void
    {
        // The atomic endpoint does NOT honour ?include or sparse ?fields — a result
        // object is `{data, meta}` only (no compound document, no `included`). An
        // ?include/?fields param on /operations is a recognized JSON:API query-param
        // name, so it is NOT rejected (no spurious 400); it is simply not processed —
        // the batch succeeds and the response carries no top-level `included` (the deliberate
        // "not part of the atomic flow" choice).
        $response = $this->atomic(
            [
                [
                    'op' => 'update',
                    'ref' => ['type' => 'articles', 'id' => '1'],
                    'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Ignoring include']],
                ],
            ],
            query: 'include=author&fields[articles]=title',
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        // The batch ran (the update applied) and the document has no `included` member —
        // the query params were not processed.
        self::assertSame('Ignoring include', $this->member($this->results($response)[0], 'data', 'attributes', 'title'));
        self::assertArrayNotHasKey('included', $this->decode($response));

        // An UNRECOGNIZED query param is still the endpoint's normal 400 (the existing
        // strict-query-param behaviour applies to /operations like any JSON:API route).
        $rejected = $this->atomic(
            [
                [
                    'op' => 'update',
                    'ref' => ['type' => 'articles', 'id' => '1'],
                    'data' => ['type' => 'articles', 'id' => '1', 'attributes' => ['title' => 'Bad param']],
                ],
            ],
            query: 'bogus=1',
        );

        self::assertSame(400, $rejected->getStatusCode(), (string) $rejected->getContent());
    }

    // ---------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------

    /**
     * Issues a `POST /operations` atomic batch, carrying the atomic `ext` media-type
     * parameter on both `Content-Type` and `Accept` as the extension requires. An
     * optional `$query` appends a query string to the endpoint (e.g. `include=author`)
     * to characterize that the atomic flow does not honour — nor spuriously reject —
     * `?include`/`?fields`.
     *
     * @param list<array<string, mixed>> $operations
     */
    protected function atomic(array $operations, ?string $contentType = null, ?string $accept = null, ?string $query = null): Response
    {
        $kernel = static::$kernel;
        self::assertNotNull($kernel);

        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';

        $server = [
            'CONTENT_TYPE' => $contentType ?? $ext,
            'HTTP_ACCEPT' => $accept ?? $ext,
        ];

        $content = \json_encode(['atomic:operations' => $operations], \JSON_THROW_ON_ERROR);

        $uri = '/operations' . ($query !== null ? '?' . $query : '');
        $request = Request::create($uri, 'POST', server: $server, content: $content);
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);

        // Rebalance the global error/exception-handler stack the kernel pushed, the
        // same way the base handle() does — PHPUnit's strict mode flags any imbalance.
        $this->restoreHandlers();

        return $response;
    }

    /**
     * The decoded `atomic:results` array.
     *
     * @return list<array<string, mixed>>
     */
    protected function results(Response $response): array
    {
        $results = $this->decode($response)['atomic:results'] ?? null;
        self::assertIsArray($results);

        /** @var list<array<string, mixed>> $results */
        return \array_values($results);
    }

    /**
     * The raw `atomic:results` array literal as it appears on the wire — used to pin
     * the JSON type of each result (an empty result is a JSON object `{}`, never the
     * array `[]` an associative decode collapses it to). Returns the substring from
     * the opening `[` after `"atomic:results":` to its matching `]`.
     */
    protected function resultsLiteral(Response $response): string
    {
        $body = (string) $response->getContent();

        $start = \strpos($body, '"atomic:results":');
        self::assertNotFalse($start, $body);
        $open = \strpos($body, '[', $start);
        self::assertNotFalse($open, $body);

        $depth = 0;
        for ($i = $open, $len = \strlen($body); $i < $len; ++$i) {
            $char = $body[$i];
            if ($char === '[') {
                ++$depth;
            } elseif ($char === ']' && --$depth === 0) {
                return \substr($body, $open, $i - $open + 1);
            }
        }

        self::fail('Unterminated atomic:results array in: ' . $body);
    }

    /**
     * The decoded `errors` array.
     *
     * @return list<array<string, mixed>>
     */
    protected function errors(Response $response): array
    {
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);

        /** @var list<array<string, mixed>> $errors */
        return \array_values($errors);
    }

    /**
     * The `data.attributes` of a primary-resource document, narrowed.
     *
     * @return array<string, mixed>
     */
    protected function attributesOf(Response $response): array
    {
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);
        $attributes = $data['attributes'] ?? null;
        self::assertIsArray($attributes);

        /** @var array<string, mixed> $attributes */
        return $attributes;
    }

    /**
     * The decoded document at a path (a relationship-linkage or related read).
     *
     * @return array<string, mixed>
     */
    protected function fetchDocument(string $path): array
    {
        return $this->decode($this->handle($path));
    }

    /**
     * The `data` linkage of a relationship-linkage read (a `{type, id}` object or null).
     *
     * @return array<string, mixed>|null
     */
    protected function linkageOf(string $path): ?array
    {
        $data = $this->fetchDocument($path)['data'] ?? null;
        if ($data === null) {
            return null;
        }
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * The sorted list of resource-identifier ids of a to-many relationship-linkage read.
     *
     * @return list<string>
     */
    protected function identifierIdsOf(string $path): array
    {
        $data = $this->fetchDocument($path)['data'] ?? null;
        self::assertIsArray($data);

        $ids = [];
        foreach ($data as $identifier) {
            self::assertIsArray($identifier);
            $id = $identifier['id'] ?? null;
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        \sort($ids);

        return $ids;
    }

    /**
     * Walks a nested-array path (`$array['a']['b']['c']`), asserting each level is an
     * array, and returns the leaf value (or null when a level is absent) — so a nested
     * document member can be read without tripping PHPStan's mixed-offset rule.
     *
     * @param array<string, mixed> $array
     */
    protected function member(array $array, string ...$keys): mixed
    {
        $value = $array;
        foreach ($keys as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
