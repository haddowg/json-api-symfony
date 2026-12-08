<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The filter-value-constraint acceptance suite (docs/data-layer.md): filters that
 * declare **value constraints** — `id` (`WhereIdIn->integer()`), `numericId`
 * (`Where->integer()`), `byCategory` (`Where->pattern(...)`) on the `articles`
 * resource, and a relation-scoped `commentId` (`Where->integer()`) on the
 * `comments` relation — asserted end-to-end on the primary collection AND the
 * related-collection endpoint.
 *
 * Abstract over the kernel so the **same assertions** run against the in-memory
 * provider ({@see InMemoryFilterValueConstraintTest}) and the Doctrine provider
 * ({@see DoctrineFilterValueConstraintTest}). The validation is **pre-provider**
 * (on the value, before the filter reaches the data layer), so a mistyped value
 * is a deliberate `400` with `source.parameter` on **both** providers — the bad
 * value never reaches the query — rather than the provider's silent non-match
 * (which is what an unvalidated mistyped value yields on both the in-memory
 * provider and this suite's loosely-typed sqlite Doctrine kernel; on a strict
 * driver such as Postgres it would instead be a PDO `500`). The `400` is what is
 * asserted below; the avoided-`500` claim is strict-driver-specific.
 *
 * With the canonical fixtures the `articles` ids are `1`-`5` and each article's
 * `comments` are wired by {@see \haddowg\JsonApiBundle\Tests\Functional\App\ArticleFixtures}.
 */
abstract class FilterValueConstraintConformanceTestCase extends JsonApiFunctionalTestCase
{
    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aMistypedConstrainedFilterValueIsACleanBadRequest(): void
    {
        // filter[id] is constrained ->integer(); "banana" is not — so it is a clean
        // 400 BEFORE any query runs. The bad value never reaches the provider, so a
        // strict driver (Postgres) cannot raise a PDO 500 (the sqlite kernel here
        // would otherwise silently non-match); either way the contract is the 400.
        $response = $this->handle('/articles?filter[id]=banana');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));

        $error = $this->firstError($this->decode($response));
        self::assertSame('400', $error['status'] ?? null);
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[id]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aMistypedMemberOfAConstrainedSetIsACleanBadRequest(): void
    {
        // Each member of an IN-style set is validated individually: 1 and 3 are
        // integers, "banana" is not — so the whole request is a 400.
        $response = $this->handle('/articles?filter[id]=1,banana,3');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[id]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aValidConstrainedFilterValueStillFiltersCorrectly(): void
    {
        // The valid integer members pass validation and filter as before.
        $document = $this->fetchDocument('/articles?filter[id]=1,4&sort=title');

        self::assertSame(['1', '4'], $this->ids($document));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aMistypedSingleScalarConstrainedFilterValueIsACleanBadRequest(): void
    {
        // numericId is a single-value Where->integer(): the single-scalar path.
        $response = $this->handle('/articles?filter[numericId]=banana');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[numericId]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aValidSingleScalarConstrainedFilterValueStillFiltersCorrectly(): void
    {
        // A valid integer passes and selects the one matching row.
        $document = $this->fetchDocument('/articles?filter[numericId]=3');

        self::assertSame(['3'], $this->ids($document));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aPatternConstrainedFilterRejectsAnUnmatchedValue(): void
    {
        // byCategory is constrained ->pattern(guide|news|opinion): "nope" fails.
        $response = $this->handle('/articles?filter[byCategory]=nope');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[byCategory]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aTrailingNewlineDoesNotSatisfyAnAnchoredPattern(): void
    {
        // The documented pattern is ECMA-262, where `$` matches only at the end of
        // the value, so a value followed by a newline is refused.
        foreach (['byCategory' => 'news%0A', 'numericId' => '3%0A'] as $key => $value) {
            $response = $this->handle('/articles?filter[' . $key . ']=' . $value);

            self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

            $error = $this->firstError($this->decode($response));
            self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
            self::assertSame(['parameter' => 'filter[' . $key . ']'], $error['source'] ?? null);
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aSetMemberWithANewlineIsRefused(): void
    {
        // Only spaces and tabs pad a member of a delimited set, so a newline before or
        // after a member stays part of it and fails the member's integer() check.
        foreach (['1,3%0A', '%0A1,3', '1,%0A3'] as $value) {
            $response = $this->handle('/articles?filter[id]=' . $value);

            self::assertSame(400, $response->getStatusCode(), $value . ': ' . $response->getContent());

            $error = $this->firstError($this->decode($response));
            self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
            self::assertSame(['parameter' => 'filter[id]'], $error['source'] ?? null);
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aSetMemberMayBePaddedWithSpacesAndTabs(): void
    {
        foreach (['1,%203', '1,%093%20'] as $value) {
            $ids = $this->ids($this->fetchDocument('/articles?filter[id]=' . $value));
            \sort($ids);

            self::assertSame(['1', '3'], $ids, $value);
        }
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aPatternCountsAMultibyteValueByCharacters(): void
    {
        // shortTitle allows one to three characters; "été" is three characters but
        // five bytes. It matches no title, so the answer is an empty collection.
        $document = $this->fetchDocument('/articles?filter[shortTitle]=%C3%A9t%C3%A9');

        self::assertSame([], $this->ids($document));

        $response = $this->handle('/articles?filter[shortTitle]=%C3%A9t%C3%A9s');
        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aValueThatIsNotValidUtf8FailsAPatternConstrainedFilter(): void
    {
        $response = $this->handle('/articles?filter[shortTitle]=%FF');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function anUnconstrainedFilterIsUnaffected(): void
    {
        // titleContains carries no constraints: any value passes, exactly as today.
        // Only "Second article" contains "article".
        $document = $this->fetchDocument('/articles?filter[titleContains]=article');

        self::assertSame(['2'], $this->ids($document));
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function anAuthorSetDefaultFilterValueIsNotValidated(): void
    {
        // The `anyTitle` filter is constrained ->pattern('^.+$') but defaults to ''
        // — a value that would VIOLATE that pattern. No filter[...] keys are
        // requested, so only the server-set default folds in; the default is trusted
        // and never validated, so the request is a 200 (not a 400), and the
        // all-matching `title LIKE '%%'` default leaves every row in place.
        $document = $this->fetchDocument('/articles?sort=title');

        self::assertSame(['5', '3', '1', '2', '4'], $this->ids($document));
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aRelatedCollectionValidatesAConstrainedRelationFilter(): void
    {
        // commentId is a relation-scoped Where->integer() on the comments relation,
        // available only on GET /articles/{id}/comments — a mistyped value is a clean
        // 400 there too, before the related-collection fetch reaches the provider.
        $response = $this->handle('/articles/1/comments?filter[commentId]=banana');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[commentId]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    #[Group('spec:fetching-filtering')]
    public function aRelatedCollectionValidConstrainedRelationFilterStillFilters(): void
    {
        // A valid integer passes; article 1 is wired to comment 1, so the
        // relation-scoped id filter selects it.
        $document = $this->fetchDocument('/articles/1/comments?filter[commentId]=1');

        $data = $document['data'] ?? null;
        self::assertIsArray($data);

        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertSame('comments', $resource['type'] ?? null);
            $id = $resource['id'] ?? null;
            self::assertIsString($id);
            $ids[] = $id;
        }

        self::assertSame(['1'], $ids);
    }

    // --- uniform relatedQuery filter-value validation ---

    #[Test]
    #[Group('spec:fetching-relationships')]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aToOneRelatedEndpointValidatesAConstrainedRelationFilter(): void
    {
        // authorId is a relation-scoped Where->integer() on the to-one `author` relation:
        // a mistyped value on the related endpoint is the same clean 400 the to-many
        // endpoint surfaces (follow-up #2 surface 1).
        $response = $this->handle('/articles/1/author?filter[authorId]=banana');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[authorId]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:profiles')]
    #[Group('spec:fetching-relationships')]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aToOneRelatedEndpointAddressesTheRelatedResourcesRelations(): void
    {
        // `relatedQuery[author]` on GET /articles/1/author names a relation of the author
        // it renders, not the author itself, and authors declare no `author` relation, so
        // the path is refused before any value is read.
        $response = $this->profileRequest('/articles/1/author?relatedQuery[author][filter][authorId]=banana');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('QUERY_PARAM_UNRECOGNIZED', $error['code'] ?? null);
        self::assertSame(['parameter' => 'relatedQuery[author]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:profiles')]
    #[Group('spec:fetching-relationships')]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function aToOneRelationshipEndpointValidatesItsOwnFilterValueAndIgnoresRelatedQuery(): void
    {
        // The relationship-linkage endpoint validates a mistyped value of its own filter
        // as the related endpoint does (follow-up #2 surface 2).
        $response = $this->profileRequest('/articles/1/relationships/author?filter[authorId]=banana');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[authorId]'], $error['source'] ?? null);

        // Its linkage is the primary data, which `relatedQuery` does not address.
        $ignored = $this->profileRequest('/articles/1/relationships/author?relatedQuery[author][filter][authorId]=banana');

        self::assertSame(200, $ignored->getStatusCode(), (string) $ignored->getContent());
        $linkage = $this->decode($ignored)['data'] ?? null;
        self::assertIsArray($linkage);
        self::assertSame('1', $linkage['id'] ?? null);
    }

    #[Test]
    #[Group('spec:profiles')]
    #[Group('spec:fetching-includes')]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function theIncludePathValidatesAMistypedRelatedQueryFilterValueOnAToOne(): void
    {
        // The profile/include path (the to-one nulling batcher) validates a relatedQuery
        // filter value too: a mistyped authorId on `GET /articles?include=author` with
        // relatedQuery[author][filter] is the endpoint's same 400, not an unvalidated
        // silent non-match (follow-up #2 surface 3, to-one nulling path).
        $response = $this->profileRequest('/articles?include=author&relatedQuery[author][filter][authorId]=banana');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[authorId]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:profiles')]
    #[Group('spec:fetching-includes')]
    #[Group('spec:fetching-filtering')]
    #[Group('spec:errors')]
    public function theIncludePathValidatesAMistypedRelatedQueryFilterValueOnAToMany(): void
    {
        // The pre-existing to-many windowing path applied relatedQuery filters with NO
        // value-validation: a mistyped commentId on `GET /articles?include=comments` with
        // relatedQuery[comments][filter] must now 400 too (follow-up #2 surface 3, to-many
        // windowing path).
        $response = $this->profileRequest('/articles?include=comments&relatedQuery[comments][filter][commentId]=banana');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());

        $error = $this->firstError($this->decode($response));
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null);
        self::assertSame(['parameter' => 'filter[commentId]'], $error['source'] ?? null);
    }

    #[Test]
    #[Group('spec:profiles')]
    #[Group('spec:fetching-includes')]
    #[Group('spec:fetching-filtering')]
    public function theIncludePathAcceptsAValidRelatedQueryFilterValue(): void
    {
        // A VALID relatedQuery filter value is not falsely rejected: an integer authorId
        // passes validation and the include path runs as before — the validator is a no-op
        // for a well-typed value (follow-up #2).
        $response = $this->profileRequest('/articles?include=author&relatedQuery[author][filter][authorId]=1');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * Issues a request under the negotiated Relationship Queries profile (its URI in
     * the `Accept` media-type `profile` parameter), so the `relatedQuery` family is
     * parsed and the include/linkage windowing path engages.
     */
    private function profileRequest(string $path): \Symfony\Component\HttpFoundation\Response
    {
        return $this->handle($path, extraServer: [
            'HTTP_ACCEPT' => 'application/vnd.api+json;profile="' . RelationshipQueriesProfile::URI . '"',
        ]);
    }

    /**
     * Fetches `$path` and returns the decoded document, asserting a 200 JSON:API
     * response.
     *
     * @return array<string, mixed>
     */
    private function fetchDocument(string $path): array
    {
        $response = $this->handle($path);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));

        return $this->decode($response);
    }

    /**
     * The ids of the document's primary `articles` data, in document order.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function ids(array $document): array
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);

        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertSame('articles', $resource['type'] ?? null);

            $id = $resource['id'] ?? null;
            self::assertIsString($id);
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * The document's first error object.
     *
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private function firstError(array $document): array
    {
        $errors = $document['errors'] ?? null;
        self::assertIsArray($errors);
        self::assertNotEmpty($errors);

        $first = $errors[0] ?? null;
        self::assertIsArray($first);

        /** @var array<string, mixed> $first */
        return $first;
    }
}
