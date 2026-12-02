<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use haddowg\JsonApiBundle\Server\ServableResourceWarmer;
use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\MtmOptionCatalog;
use haddowg\JsonApiBundle\Tests\Functional\App\RelationOrder\CollectingLogger;
use PHPUnit\Framework\Attributes\Test;

/**
 * A MorphToMany declared with identifiedBy() over agencies, advertisers and publishers,
 * read from join rows and written by fillUsing(). The hiding variants hide agency 2
 * from the agencies' provider, so every read leaves it out before any page or count.
 *
 * The documents under `App/IdentifiedMorphMany/documents` are the exact response
 * bodies, shared byte for byte with the Laravel adapter's twin of this suite. Set
 * `UPDATE_MTM_DOCUMENTS=1` to rewrite them, and read the diff.
 */
abstract class IdentifiedMorphToManyConformanceTestCase extends JsonApiFunctionalTestCase
{
    use RenderedLinkageAssertions;

    public const string COUNTS_ACCEPT = 'application/vnd.api+json;profile="' . CountableProfile::URI . '"';

    /**
     * Each shared document: its request, the `Accept` it sends and its status.
     *
     * @var array<string, array{0: string, 1: ?string, 2: int}>
     */
    public const array DOCUMENTS = [
        'collection' => ['/users', null, 200],
        'include' => ['/users/1?include=companies', null, 200],
        'sparse-include' => ['/users/1?include=companies&fields[users]=companies&fields[agencies]=name', null, 200],
        'with-count' => ['/users?withCount=companies', self::COUNTS_ACCEPT, 200],
        'related' => ['/users/1/companies', null, 200],
        'related-page' => ['/users/1/companies?page[number]=2&page[size]=2&withCount=_self_', self::COUNTS_ACCEPT, 200],
        'related-sparse' => ['/users/1/companies?fields[advertisers]=code', null, 200],
        'relationship' => ['/users/1/relationships/companies', null, 200],
        'relationship-page' => ['/users/1/relationships/companies?page[number]=2&page[size]=2&withCount=_self_', self::COUNTS_ACCEPT, 200],
        'relationship-sort' => ['/users/1/relationships/companies?sort=name', null, 400],
        'related-sort' => ['/users/1/companies?sort=name', null, 400],
        'related-filter' => ['/users/1/companies?filter[name]=Agency', null, 400],
        'queried-parent' => ['/targets/1', null, 200],
        'queried-with-count' => ['/targets/1?withCount=options', self::COUNTS_ACCEPT, 200],
        'queried-include' => ['/targets/1?include=options', null, 400],
        'queried-relationship' => ['/targets/1/relationships/options', null, 200],
        'queried-relationship-query' => ['/targets/1/relationships/options?filter[search]=north&filter[advertiser]=42&sort=-label&page[number]=1&page[size]=1&withCount=_self_', self::COUNTS_ACCEPT, 200],
        'queried-relationship-filter' => ['/targets/1/relationships/options?filter[name]=North', null, 400],
        'queried-relationship-sort' => ['/targets/1/relationships/options?sort=name', null, 400],
        'queried-related' => ['/targets/1/options', null, 404],
    ];

    /**
     * The relations whose relationship object requires `data`, by type.
     */
    private const array REQUIRED_LINKAGE = [
        'accounts' => ['companies', 'rankedCompanies'],
        'tag-accounts' => ['tagged', 'looseTagged'],
        'users' => ['companies'],
    ];

    private const array USER_ONE = ['agencies:1', 'advertisers:1', 'publishers:1', 'agencies:2', 'advertisers:2', 'agencies:3'];

    /**
     * User one's companies as the declared `accounts.companies` reads them: by stored
     * type, then id.
     */
    private const array ACCOUNT_ONE = ['advertisers:1', 'advertisers:2', 'agencies:1', 'agencies:2', 'agencies:3', 'publishers:1'];

    /**
     * Whether agency 2 is hidden from the agencies' provider.
     */
    abstract protected function hides(): bool;

    /**
     * @return list<string> the user's stored companies as `type:id`, in stored order
     */
    abstract protected function storedCompanies(int $user): array;

    /**
     * Stores a join row naming `$type` for user `$user`.
     */
    abstract protected function storeCompany(int $user, string $type, int $id): void;

    /**
     * @return array<string, int|null> each of the user's stored companies as `type:id` to its position, in position order
     */
    abstract protected function storedPositions(int $user): array;

    #[Test]
    public function everyResponseIsItsSharedDocument(): void
    {
        foreach (self::DOCUMENTS as $name => [$path, $accept, $status]) {
            $response = $this->handle($path, 'GET', null, $accept !== null ? ['HTTP_ACCEPT' => $accept] : []);
            self::assertSame($status, $response->getStatusCode(), $path . ': ' . $response->getContent());

            $file = __DIR__ . '/App/IdentifiedMorphMany/documents/' . ($this->hides() ? 'hidden' : 'plain') . '/' . $name . '.json';
            if (\getenv('UPDATE_MTM_DOCUMENTS') === '1') {
                if (!\is_dir(\dirname($file))) {
                    \mkdir(\dirname($file), 0o777, true);
                }
                \file_put_contents($file, (string) $response->getContent());
            }

            self::assertFileExists($file);
            self::assertSame(\file_get_contents($file), $response->getContent(), $path);
        }
    }

    #[Test]
    public function everyRelationshipTheDocumentRequiresDataOfCarriesIt(): void
    {
        $required = $this->requiredLinkage();
        // The Laravel adapter's twin asserts the same relations.
        self::assertSame(self::REQUIRED_LINKAGE, $required);

        foreach (['/users', '/users?include=companies', '/accounts', '/accounts?include=companies,rankedCompanies', '/tag-accounts', '/tag-accounts?include=tagged,looseTagged'] as $path) {
            $this->assertRequiredLinkageRenders($required, $this->get($path), $path);
        }
    }

    #[Test]
    public function theLinkageKeepsPairOrderAndDropsOnlyAHiddenMember(): void
    {
        self::assertSame($this->visible(self::USER_ONE), $this->keys($this->at($this->get('/users/1'), 'data', 'relationships', 'companies', 'data')));
    }

    #[Test]
    public function theRelatedEndpointPagesInPairOrderWithExactTotals(): void
    {
        $visible = $this->visible(self::USER_ONE);
        $total = \count($visible);

        foreach ([1, 2, 3] as $number) {
            $document = $this->get('/users/1/companies?withCount=_self_&page[size]=2&page[number]=' . $number, self::COUNTS_ACCEPT);
            self::assertSame(\array_slice($visible, ($number - 1) * 2, 2), $this->keys($this->at($document, 'data')), 'page ' . $number);
            self::assertSame($total, $this->at($document, 'meta', 'total'));
            self::assertSame($total, $this->at($document, 'meta', 'page', 'total'));
        }
    }

    #[Test]
    public function withCountCountsTheAdmittedPairsOnOneParent(): void
    {
        $document = $this->get('/users/1?withCount=companies', self::COUNTS_ACCEPT);

        self::assertSame(\count($this->visible(self::USER_ONE)), $this->at($document, 'data', 'relationships', 'companies', 'meta', 'total'));
    }

    #[Test]
    public function anIncludeRendersEachAdmittedMemberOnce(): void
    {
        $document = $this->get('/users?include=companies');

        $included = $this->keys($this->at($document, 'included'));
        $expected = $this->visible(['agencies:1', 'advertisers:1', 'publishers:1', 'agencies:2', 'advertisers:2', 'agencies:3']);
        self::assertSame($expected, $included);
    }

    #[Test]
    public function theRelationshipEndpointPagesInPairOrderWithExactTotals(): void
    {
        $visible = $this->visible(self::USER_ONE);

        foreach ([1, 2, 3] as $number) {
            $document = $this->get('/users/1/relationships/companies?withCount=_self_&page[size]=2&page[number]=' . $number, self::COUNTS_ACCEPT);
            self::assertSame(\array_slice($visible, ($number - 1) * 2, 2), $this->keys($this->at($document, 'data')), 'page ' . $number);
            self::assertSame($number < 3, $this->at($document, 'links', 'next') !== null, 'page ' . $number);
        }
    }

    #[Test]
    public function aCountFreeRelationshipPageKnowsWhetherMoreFollow(): void
    {
        $last = $this->get('/users/1/relationships/companies?page[size]=2&page[number]=3');
        self::assertNull($this->at($last, 'links', 'next'));

        $first = $this->get('/users/1/relationships/companies?page[size]=2&page[number]=1');
        self::assertNotNull($this->at($first, 'links', 'next'));
    }

    #[Test]
    public function theProjectedRelationshipEndpointTakesTheRelatedEndpointsPageParameters(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $paths = $this->at(\json_decode((string) \json_encode($factory->forServer()->toArray()), true), 'paths');

        $names = static fn(mixed $operation): array => \array_map(
            static fn(mixed $parameter): mixed => \is_array($parameter) ? $parameter['name'] ?? null : null,
            \is_array($operation) && \is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [],
        );

        $relationship = $names($this->at($paths, '/users/{id}/relationships/companies', 'get'));
        $related = $names($this->at($paths, '/users/{id}/companies', 'get'));
        self::assertSame(['page', 'withCount'], $relationship);
        self::assertSame(\array_values(\array_intersect($related, ['page', 'withCount'])), $relationship);
    }

    #[Test]
    public function theRelationshipEndpointRefusesAFilter(): void
    {
        $response = $this->handle('/users/1/relationships/companies?filter[name]=Agency');

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
    }

    #[Test]
    public function anUndeclaredStoredTypeIsAServerError(): void
    {
        $this->storeCompany(2, 'regions', 1);

        $response = $this->handle('/users/2');

        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
    }

    #[Test]
    public function aReplaceWritesThroughTheHookAndKeepsAHiddenMember(): void
    {
        $response = $this->handle('/users/1/relationships/companies', 'PATCH', ['data' => [
            ['type' => 'publishers', 'id' => '1'],
            ['type' => 'agencies', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $stored = $this->hides() ? ['agencies:1', 'publishers:1', 'agencies:2'] : ['agencies:1', 'publishers:1'];
        self::assertSame($stored, $this->storedCompanies(1));
        self::assertSame(['agencies:1', 'publishers:1'], $this->keys($this->at($this->get('/users/1/relationships/companies'), 'data')));
    }

    #[Test]
    public function anAddWritesThroughTheHook(): void
    {
        $response = $this->handle('/users/3/relationships/companies', 'POST', ['data' => [
            ['type' => 'advertisers', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame(['agencies:1', 'publishers:1', 'advertisers:1'], $this->storedCompanies(3));
        self::assertSame(['agencies:1', 'publishers:1', 'advertisers:1'], $this->keys($this->at($this->get('/users/3/companies'), 'data')));
    }

    #[Test]
    public function aDeclaredRelationsLinkageDropsOnlyAHiddenMember(): void
    {
        self::assertSame($this->visible(self::ACCOUNT_ONE), $this->keys($this->at($this->get('/accounts/1'), 'data', 'relationships', 'companies', 'data')));
    }

    #[Test]
    public function aDeclaredRelationsEndpointsPageTheAdmittedRowsWithExactTotals(): void
    {
        $visible = $this->visible(self::ACCOUNT_ONE);
        $total = \count($visible);

        foreach (['/accounts/1/companies', '/accounts/1/relationships/companies'] as $path) {
            foreach ([1, 2, 3] as $number) {
                $document = $this->get($path . '?withCount=_self_&page[size]=2&page[number]=' . $number, self::COUNTS_ACCEPT);
                self::assertSame(\array_slice($visible, ($number - 1) * 2, 2), $this->keys($this->at($document, 'data')), $path . ' page ' . $number);
                if (\str_contains($path, 'relationships')) {
                    self::assertSame($number < 3, $this->at($document, 'links', 'next') !== null, $path . ' page ' . $number);
                } else {
                    self::assertSame($total, $this->at($document, 'meta', 'total'), $path);
                }
            }
        }
    }

    #[Test]
    public function aDeclaredRelationsReplaceWritesItsRowsAndKeepsAHiddenMember(): void
    {
        $response = $this->handle('/accounts/1/relationships/companies', 'PATCH', ['data' => [
            ['type' => 'publishers', 'id' => '1'],
            ['type' => 'agencies', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $stored = $this->hides() ? ['agencies:1', 'publishers:1', 'agencies:2'] : ['agencies:1', 'publishers:1'];
        self::assertSame($stored, $this->storedCompanies(1));
        self::assertSame(['agencies:1', 'publishers:1'], $this->keys($this->at($this->get('/accounts/1/relationships/companies'), 'data')));
    }

    #[Test]
    public function aDeclaredRelationsAddAndRemoveWriteItsRows(): void
    {
        $response = $this->handle('/accounts/3/relationships/companies', 'POST', ['data' => [
            ['type' => 'advertisers', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['agencies:1', 'publishers:1', 'advertisers:1'], $this->storedCompanies(3));

        $response = $this->handle('/accounts/3/relationships/companies', 'DELETE', ['data' => [
            ['type' => 'agencies', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['publishers:1', 'advertisers:1'], $this->storedCompanies(3));
    }

    #[Test]
    public function anOpenPivotsExtraMembersReachItsEntryOnTheRowsADeclaredRelationWrites(): void
    {
        $response = $this->handle('/tag-accounts/3/relationships/tagged', 'POST', ['data' => [
            ['type' => 'agencies', 'id' => '1', 'meta' => ['pivot' => ['rank' => 7]]],
            ['type' => 'advertisers', 'id' => '1', 'meta' => ['pivot' => ['rank' => 9.0]]],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        // An existing row sending only extra members is updated, a new row takes them as it is written.
        self::assertSame(['publishers:1' => 1, 'agencies:1' => 7, 'advertisers:1' => 9], $this->storedPositions(3));

        $wrong = $this->handle('/tag-accounts/3/relationships/tagged', 'POST', ['data' => [
            ['type' => 'publishers', 'id' => '1', 'meta' => ['pivot' => ['rank' => 'first']]],
        ]]);
        self::assertSame(422, $wrong->getStatusCode(), (string) $wrong->getContent());
    }

    #[Test]
    public function aClosureRelationDeclaringOnlyTheEntryFillsTheRowsItsHookWrites(): void
    {
        $response = $this->handle('/tag-accounts/4/relationships/looseTagged', 'PATCH', ['data' => [
            ['type' => 'publishers', 'id' => '1', 'meta' => ['pivot' => ['rank' => 5]]],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame(['publishers:1' => 5], $this->storedPositions(4));
    }

    #[Test]
    public function aPositionedReplaceWritesIndexesAndKeepsAHiddenMemberAfterThem(): void
    {
        $response = $this->handle('/accounts/1/relationships/rankedCompanies', 'PATCH', ['data' => [
            ['type' => 'agencies', 'id' => '3'],
            ['type' => 'publishers', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $stored = $this->hides()
            ? ['agencies:3' => 0, 'publishers:1' => 1, 'agencies:2' => 2]
            : ['agencies:3' => 0, 'publishers:1' => 1];
        self::assertSame($stored, $this->storedPositions(1));
        self::assertSame(['agencies:3', 'publishers:1'], $this->keys($this->at($this->get('/accounts/1/relationships/rankedCompanies'), 'data')));
    }

    #[Test]
    public function aWriteNamingAMissingRowIsNotFoundAndStoresNothing(): void
    {
        $before = ['user' => $this->storedCompanies(1), 'account' => $this->storedCompanies(3)];
        $writes = [
            ['/users/1/relationships/companies', 'PATCH', ['data' => [['type' => 'publishers', 'id' => '1'], ['type' => 'publishers', 'id' => '99']]]],
            ['/users/1/relationships/companies', 'POST', ['data' => [['type' => 'advertisers', 'id' => '99']]]],
            ['/users/1', 'PATCH', ['data' => ['type' => 'users', 'id' => '1', 'relationships' => ['companies' => ['data' => [['type' => 'publishers', 'id' => '99']]]]]]],
            ['/accounts/3/relationships/companies', 'PATCH', ['data' => [['type' => 'publishers', 'id' => '1'], ['type' => 'publishers', 'id' => '99']]]],
            ['/accounts/3/relationships/companies', 'POST', ['data' => [['type' => 'advertisers', 'id' => '99']]]],
            ['/accounts/3', 'PATCH', ['data' => ['type' => 'accounts', 'id' => '3', 'relationships' => ['companies' => ['data' => [['type' => 'publishers', 'id' => '99']]]]]]],
        ];
        foreach ($writes as [$path, $method, $body]) {
            $response = $this->handle($path, $method, $body);
            self::assertSame(404, $response->getStatusCode(), $method . ' ' . $path . ': ' . $response->getContent());
        }

        self::assertSame($before, ['user' => $this->storedCompanies(1), 'account' => $this->storedCompanies(3)]);
    }

    #[Test]
    public function removingAMissingRowIsNotFoundAndRemovingANonMemberChangesNothing(): void
    {
        $before = $this->storedCompanies(3);
        foreach (['/users/3/relationships/companies', '/accounts/3/relationships/companies'] as $path) {
            $missing = $this->handle($path, 'DELETE', ['data' => [['type' => 'publishers', 'id' => '99']]]);
            self::assertSame(404, $missing->getStatusCode(), $path . ': ' . $missing->getContent());

            $nonMember = $this->handle($path, 'DELETE', ['data' => [['type' => 'advertisers', 'id' => '2']]]);
            self::assertSame(200, $nonMember->getStatusCode(), $path . ': ' . $nonMember->getContent());
        }

        self::assertSame($before, $this->storedCompanies(3));
    }

    #[Test]
    public function aQueriedRelationRendersOnlyLinksOnItsParentAndNeverRunsTheClosure(): void
    {
        MtmOptionCatalog::reset();

        foreach (['/targets', '/targets/1'] as $path) {
            $document = $this->get($path);
            $parent = \str_ends_with($path, '/1') ? $this->at($document, 'data') : $this->at($document, 'data', '0');
            $id = $this->at($parent, 'id');
            self::assertIsString($id);
            self::assertSame(['links' => ['self' => ['href' => 'https://example.test/targets/' . $id . '/relationships/options']]], $this->at($parent, 'relationships', 'options'), $path);
        }
        self::assertSame(0, MtmOptionCatalog::$queries);
    }

    #[Test]
    public function warmUpReportsNoInMemoryQueryForAQueriedRelation(): void
    {
        $logger = static::getContainer()->get('logger');
        self::assertInstanceOf(CollectingLogger::class, $logger);
        $warmer = static::getContainer()->get(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);
        $logger->reset();

        $warmer->warmUp(\sys_get_temp_dir());

        $notices = $logger->messages('notice');
        self::assertNotSame([], $notices);
        foreach ($notices as $notice) {
            self::assertStringNotContainsString('"options"', $notice);
        }
    }

    #[Test]
    public function aQueriedRelationshipEndpointPagesThroughTheClosure(): void
    {
        MtmOptionCatalog::reset();

        $all = ['agencies:1', 'agencies:3', 'publishers:1', 'advertisers:2', 'advertisers:1'];
        foreach ([1, 2, 3] as $number) {
            $document = $this->get('/targets/1/relationships/options?withCount=_self_&page[size]=2&page[number]=' . $number, self::COUNTS_ACCEPT);
            self::assertSame(\array_slice($all, ($number - 1) * 2, 2), $this->keys($this->at($document, 'data')), 'page ' . $number);
            self::assertSame(5, $this->at($document, 'meta', 'total'));
        }
        self::assertSame(3, MtmOptionCatalog::$queries);

        $filtered = $this->get('/targets/1/relationships/options?filter[search]=north&filter[advertiser]=42');
        self::assertSame(['advertisers:2', 'advertisers:1'], $this->keys($this->at($filtered, 'data')));
        self::assertSame(['label' => 'Northern Lights'], $this->at($filtered, 'data', '0', 'meta', 'pivot'));
    }

    #[Test]
    public function aQueriedRelationsRelatedEndpointPagesThroughTheClosureAndLoadsThePage(): void
    {
        MtmOptionCatalog::reset();

        $document = $this->get('/targets/1/reachableOptions?filter[advertiser]=42&sort=-label&page[size]=2');

        self::assertSame(['advertisers:1', 'advertisers:2'], $this->keys($this->at($document, 'data')));
        self::assertSame(['Advertiser One', 'Advertiser Two'], [$this->at($document, 'data', '0', 'attributes', 'name'), $this->at($document, 'data', '1', 'attributes', 'name')]);
        self::assertSame(1, MtmOptionCatalog::$queries);
    }

    #[Test]
    public function aQueriedRelationsWriteRunsFillUsingAndRendersTheLinkageThroughTheClosure(): void
    {
        MtmOptionCatalog::reset();

        $response = $this->handle('/targets/3/relationships/options', 'PATCH', ['data' => [
            ['type' => 'publishers', 'id' => '1'],
            ['type' => 'agencies', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame([['publishers:1', 'agencies:1']], MtmOptionCatalog::$writes);
        self::assertSame(['agencies:1', 'agencies:3', 'publishers:1', 'advertisers:2', 'advertisers:1'], $this->keys($this->at($this->decode($response), 'data')));
    }

    #[Test]
    public function aQueriedRelationsProjectedEndpointTakesItsFiltersSortsAndPage(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $document = \json_decode((string) \json_encode($factory->forServer()->toArray()), true);

        $names = \array_map(
            static fn(mixed $parameter): mixed => \is_array($parameter) ? $parameter['name'] ?? null : null,
            (array) $this->at($document, 'paths', '/targets/{id}/relationships/options', 'get', 'parameters'),
        );
        self::assertSame(['filter[search]', 'filter[advertiser]', 'sort', 'page', 'withCount'], $names);
        self::assertNull($this->at($document, 'paths', '/targets/{id}/options'));
        self::assertNull($this->at($document, 'components', 'schemas', 'TargetsOptionsRelationship', 'examples'));
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    protected function visible(array $keys): array
    {
        return $this->hides() ? \array_values(\array_diff($keys, ['agencies:2'])) : $keys;
    }

    /**
     * @return array<string, mixed>
     */
    protected function get(string $path, ?string $accept = null): array
    {
        $response = $this->handle($path, 'GET', null, $accept !== null ? ['HTTP_ACCEPT' => $accept] : []);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $this->decode($response);
    }

    /**
     * @return list<string>
     */
    protected function keys(mixed $data): array
    {
        self::assertIsArray($data);

        $keys = [];
        foreach ($data as $member) {
            $type = $this->at($member, 'type');
            $id = $this->at($member, 'id');
            self::assertIsString($type);
            self::assertIsString($id);
            $keys[] = $type . ':' . $id;
        }

        return $keys;
    }

    protected function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($value)) {
                return null;
            }
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
