<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\HookedRowsMtmUserResource;
use haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorphMany\NamingMtmAdvertiserResource;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A MorphToMany declared with identifiedByRows() and fillUsing(): the declared link rows
 * drive its reads, `WhereMorph` among them, and the hook every write, so the persister
 * never writes its rows from a plan. Core refuses to plan one for such a relation, so a
 * write that reached the persister's link-row path would fail rather than pass.
 */
abstract class HookedLinkRowsConformanceTestCase extends JsonApiFunctionalTestCase
{
    protected function setUp(): void
    {
        HookedRowsMtmUserResource::reset();
        NamingMtmAdvertiserResource::$named = [];
        parent::setUp();
    }

    /**
     * @return list<string> the user's stored companies as `type:id`, in stored order
     */
    abstract protected function storedCompanies(int $user): array;

    /**
     * @return array<string, int|null> each of the user's stored companies as `type:id` to its position, in position order
     */
    abstract protected function storedPositions(int $user): array;

    /**
     * Stores a link row naming the stored type `$type` for user `$user`.
     */
    abstract protected function storeCompany(int $user, string $type, int $id): void;

    #[Test]
    public function aMorphFilterComparesTheDeclaredRows(): void
    {
        self::assertSame(['1', '2'], $this->ids($this->get('/users?filter[company][type]=advertisers&filter[company][id]=2')));
        self::assertSame(['1', '3'], $this->ids($this->get('/users?filter[company][type]=publishers&filter[company][id]=1')));
        self::assertSame([], $this->ids($this->get('/users?filter[company][type]=publishers&filter[company][id]=9')));
    }

    #[Test]
    public function everyStoredValueATypeMapsReadsAndFiltersAsThatType(): void
    {
        $this->storeCompany(4, 'agency', 3);

        self::assertSame(['agencies:3'], $this->keys($this->at($this->get('/users/4'), 'data', 'relationships', 'companies', 'data')));
        self::assertSame(['1', '4'], $this->ids($this->get('/users?filter[company][type]=agencies&filter[company][id]=3')));

        $response = $this->handle('/users/4/relationships/companies', 'POST', ['data' => [['type' => 'advertisers', 'id' => '1']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['agency:3', 'advertisers:1'], $this->storedCompanies(4));
        self::assertSame(['advertisers:1', 'agencies:3'], $this->keys($this->at($this->get('/users/4'), 'data', 'relationships', 'companies', 'data')));
        self::assertSame([['companies', Mode::Add, ['advertisers:1']]], HookedRowsMtmUserResource::$fills);
    }

    #[Test]
    public function theLinkageStillReadsTheDeclaredRows(): void
    {
        self::assertSame(
            ['advertisers:1', 'advertisers:2', 'agencies:1', 'agencies:2', 'agencies:3', 'publishers:1'],
            $this->keys($this->at($this->get('/users/1'), 'data', 'relationships', 'companies', 'data')),
        );
    }

    #[Test]
    public function anUpdateWritesThroughTheHookBeforeTheUpdateHookSeesTheChange(): void
    {
        $response = $this->handle('/users/3', 'PATCH', ['data' => [
            'type' => 'users',
            'id' => '3',
            'relationships' => ['companies' => ['data' => [
                ['type' => 'publishers', 'id' => '1'],
                ['type' => 'advertisers', 'id' => '2'],
            ]]],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame([['companies', Mode::Replace, ['publishers:1', 'advertisers:2']]], HookedRowsMtmUserResource::$fills);
        self::assertSame(['publishers:1', 'advertisers:2'], $this->storedCompanies(3));

        self::assertCount(1, HookedRowsMtmUserResource::$updates);
        $seen = HookedRowsMtmUserResource::$updates[0];
        self::assertSame(['publishers:1', 'advertisers:2'], $seen['current']);
        $this->assertSnapshot(['agencies:1', 'publishers:1'], $seen['snapshot']);
    }

    #[Test]
    public function theRelationshipEndpointWritesThroughTheHookInEveryMode(): void
    {
        $response = $this->handle('/users/3/relationships/companies', 'POST', ['data' => [['type' => 'advertisers', 'id' => '1']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['agencies:1', 'publishers:1', 'advertisers:1'], $this->storedCompanies(3));

        $response = $this->handle('/users/3/relationships/companies', 'DELETE', ['data' => [['type' => 'agencies', 'id' => '1']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['publishers:1', 'advertisers:1'], $this->storedCompanies(3));

        $response = $this->handle('/users/3/relationships/companies', 'PATCH', ['data' => [['type' => 'agencies', 'id' => '3']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['agencies:3'], $this->storedCompanies(3));
        self::assertSame(['agencies:3'], $this->keys($this->at($this->decode($response), 'data')));

        self::assertSame([
            ['companies', Mode::Add, ['advertisers:1']],
            ['companies', Mode::Remove, ['agencies:1']],
            ['companies', Mode::Replace, ['agencies:3']],
        ], HookedRowsMtmUserResource::$fills);
    }

    #[Test]
    public function aReplaceNamesTheMembersItRemovesByTheirStoredPairs(): void
    {
        // User one links advertisers 1 and 2; the replace drops both and adds none.
        $response = $this->handle('/users/1/relationships/companies', 'PATCH', ['data' => [['type' => 'agencies', 'id' => '1']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([1 => true, 2 => true], NamingMtmAdvertiserResource::$named);

        NamingMtmAdvertiserResource::$named = [];
        $response = $this->handle('/users/2', 'PATCH', ['data' => [
            'type' => 'users',
            'id' => '2',
            'relationships' => ['companies' => ['data' => [['type' => 'advertisers', 'id' => '1']]]],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([1 => true, 2 => true], NamingMtmAdvertiserResource::$named);
    }

    #[Test]
    public function aPositionedRelationsHookDecidesTheRowsAndTheLinkageTheirPositions(): void
    {
        $response = $this->handle('/users/3/relationships/rankedCompanies', 'PATCH', ['data' => [
            ['type' => 'advertisers', 'id' => '1'],
            ['type' => 'publishers', 'id' => '1'],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame([['rankedCompanies', Mode::Replace, ['advertisers:1', 'publishers:1']]], HookedRowsMtmUserResource::$fills);
        self::assertSame(['advertisers:1' => 0, 'publishers:1' => 1], $this->storedPositions(3));
        self::assertSame(['advertisers:1', 'publishers:1'], $this->keys($this->at($this->get('/users/3/relationships/rankedCompanies'), 'data')));
    }

    #[Test]
    public function anAtomicBatchAddsAParentByLidAndWritesItsRowsThroughTheHook(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => [
                'type' => 'users',
                'lid' => 'new',
                'attributes' => ['name' => 'Eve'],
                'relationships' => ['companies' => ['data' => [['type' => 'publishers', 'id' => '1']]]],
            ]],
            ['op' => 'update', 'ref' => ['type' => 'users', 'lid' => 'new'], 'data' => [
                'type' => 'users',
                'lid' => 'new',
                'relationships' => ['companies' => ['data' => [['type' => 'publishers', 'id' => '1'], ['type' => 'agencies', 'id' => '3']]]],
            ]],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $id = $this->at($this->decode($response), 'atomic:results', '0', 'data', 'id');
        self::assertIsString($id);
        self::assertSame(['publishers:1', 'agencies:3'], $this->storedCompanies((int) $id));
        self::assertSame([
            ['companies', Mode::Replace, ['publishers:1']],
            ['companies', Mode::Replace, ['publishers:1', 'agencies:3']],
        ], HookedRowsMtmUserResource::$fills);
    }

    #[Test]
    public function anAtomicBatchUpdatesAParentsRowsThroughTheHook(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'users', 'id' => '3'], 'data' => [
                'type' => 'users',
                'id' => '3',
                'relationships' => ['companies' => ['data' => [['type' => 'advertisers', 'id' => '2']]]],
            ]],
            ['op' => 'add', 'ref' => ['type' => 'users', 'id' => '3', 'relationship' => 'companies'], 'data' => [['type' => 'agencies', 'id' => '1']]],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame(['advertisers:2', 'agencies:1'], $this->storedCompanies(3));
        self::assertSame([
            ['companies', Mode::Replace, ['advertisers:2']],
            ['companies', Mode::Add, ['agencies:1']],
        ], HookedRowsMtmUserResource::$fills);
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    private function atomic(array $operations): Response
    {
        $kernel = static::$kernel;
        self::assertNotNull($kernel);
        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        $request = Request::create('/operations', 'POST', server: ['CONTENT_TYPE' => $ext, 'HTTP_ACCEPT' => $ext], content: \json_encode(['atomic:operations' => $operations], \JSON_THROW_ON_ERROR));
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
        $this->restoreHandlers();

        return $response;
    }

    /**
     * @param list<string>      $expected the rows as loaded
     * @param list<string>|null $snapshot the snapshot the before-update hook read, `null` with no Doctrine collection
     */
    abstract protected function assertSnapshot(array $expected, ?array $snapshot): void;

    /**
     * @return array<string, mixed>
     */
    protected function get(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $this->decode($response);
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private function ids(array $document): array
    {
        $data = $this->at($document, 'data');
        self::assertIsArray($data);

        return \array_values(\array_map(function (mixed $member): string {
            $id = $this->at($member, 'id');
            self::assertIsString($id);

            return $id;
        }, $data));
    }

    /**
     * @return list<string>
     */
    private function keys(mixed $data): array
    {
        self::assertIsArray($data);

        return \array_values(\array_map(function (mixed $member): string {
            $type = $this->at($member, 'type');
            $id = $this->at($member, 'id');
            self::assertIsString($type);
            self::assertIsString($id);

            return $type . ':' . $id;
        }, $data));
    }

    private function at(mixed $value, string ...$keys): mixed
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
