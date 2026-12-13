<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit\BcScenario;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Checks before commit: a parent must hold exactly one `main` entry, and an entry names its
 * parent to check whenever it is written. Each write, and each Atomic Operations batch as a
 * whole, checks every parent it touched once everything is applied, reports every failure
 * in one document located where the client can find the resource, and rolls back. Runs on
 * the Doctrine and in-memory kernels.
 *
 * The seed: parents alpha (1), beta (2) and gamma (3); alpha holds main entry 1 and side
 * entry 2, beta main entry 3, gamma none.
 */
abstract class BeforeCommitValidationConformanceTestCase extends JsonApiFunctionalTestCase
{
    protected function tearDown(): void
    {
        BcScenario::reset();
        parent::tearDown();
    }

    #[Test]
    public function aCreateThatKeepsTheParentValidCommits(): void
    {
        $response = $this->handle('/bcEntries', 'POST', $this->entry(kind: 'side', parent: '1'));

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha'], BcScenario::$checked);
        self::assertCount(4, $this->entries());
    }

    #[Test]
    public function aCreateThatBreaksTheParentRollsBack(): void
    {
        $response = $this->handle('/bcEntries', 'POST', $this->entry(kind: 'main', parent: '1'));

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertSame('ONE_MAIN_ENTRY', $errors[0]['code'] ?? null);
        // The parent is not the resource the request sent, so its pointer goes.
        self::assertArrayNotHasKey('source', $errors[0]);
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($errors[0]));
        self::assertCount(3, $this->entries());
    }

    #[Test]
    public function anUpdateThatBreaksTheParentRollsBack(): void
    {
        $response = $this->handle('/bcEntries/1', 'PATCH', $this->entry(id: '1', kind: 'side'));

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($this->errors($response)[0]));
        self::assertSame('main', $this->entries()[1]['kind']);
    }

    #[Test]
    public function theRequestsOwnResourceKeepsItsPointer(): void
    {
        $response = $this->handle('/bcParents/1', 'PATCH', ['data' => ['type' => 'bcParents', 'id' => '1', 'attributes' => ['name' => 'invalid']]]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertSame(['pointer' => '/data/attributes/name'], $errors[0]['source'] ?? null);
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($errors[0]));
        self::assertSame(['alpha', 'beta', 'gamma'], $this->parentNames());
    }

    #[Test]
    public function aDeleteChecksTheParentItLeaves(): void
    {
        $refused = $this->handle('/bcEntries/1', 'DELETE');

        self::assertSame(422, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertCount(3, $this->entries());

        BcScenario::reset();
        $response = $this->handle('/bcEntries/2', 'DELETE');

        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha'], BcScenario::$checked);
        self::assertSame([1, 3], \array_keys($this->entries()));
    }

    #[Test]
    public function aRelationshipWriteMovingAChildChecksBothParentsAndReportsBoth(): void
    {
        $response = $this->handle('/bcEntries/3/relationships/parent', 'PATCH', ['data' => ['type' => 'bcParents', 'id' => '1']]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['beta', 'alpha'], BcScenario::$checked);
        $errors = $this->errors($response);
        self::assertCount(2, $errors);
        self::assertSame(['type' => 'bcParents', 'id' => '2'], $this->metaResource($errors[0]));
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($errors[1]));
        self::assertSame('2', $this->entries()[3]['parent']);
    }

    #[Test]
    public function aRelationshipWriteKeepingBothParentsValidCommits(): void
    {
        $response = $this->handle('/bcEntries/2/relationships/parent', 'PATCH', ['data' => ['type' => 'bcParents', 'id' => '2']]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha', 'beta'], BcScenario::$checked);
        self::assertSame('2', $this->entries()[2]['parent']);
    }

    #[Test]
    public function aToManyAddOnTheParentChecksTheMembersFormerParent(): void
    {
        $response = $this->handle('/bcParents/1/relationships/entries', 'POST', ['data' => [['type' => 'bcEntries', 'id' => '3']]]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['beta', 'alpha'], BcScenario::$checked);
        $errors = $this->errors($response);
        self::assertSame([['type' => 'bcParents', 'id' => '2'], ['type' => 'bcParents', 'id' => '1']], \array_map($this->metaResource(...), $errors));
        // A relationship endpoint's document is linkage, so neither error keeps a pointer.
        self::assertSame([null, null], \array_map($this->pointer(...), $errors));
        self::assertSame('2', $this->entries()[3]['parent']);
    }

    #[Test]
    public function aToManyAddOfAMemberAlreadyThereMovesNothing(): void
    {
        $response = $this->handle('/bcParents/1/relationships/entries', 'POST', ['data' => [['type' => 'bcEntries', 'id' => '1']]]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha'], BcScenario::$checked);
    }

    #[Test]
    public function aToManyRemoveChecksTheParentOnce(): void
    {
        $response = $this->handle('/bcParents/1/relationships/entries', 'DELETE', ['data' => [['type' => 'bcEntries', 'id' => '2']]]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha'], BcScenario::$checked);
        self::assertNull($this->entries()[2]['parent']);
    }

    #[Test]
    public function aCreateWithAToManyChecksTheParentTheMemberLeft(): void
    {
        $response = $this->handle('/bcParents', 'POST', ['data' => ['type' => 'bcParents', 'attributes' => ['name' => 'delta'], 'relationships' => ['entries' => ['data' => [['type' => 'bcEntries', 'id' => '3']]]]]]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['beta', 'delta'], BcScenario::$checked);
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertNull($this->pointer($errors[0]));
        self::assertSame(['type' => 'bcParents', 'id' => '2'], $this->metaResource($errors[0]));
        self::assertSame(['alpha', 'beta', 'gamma'], $this->parentNames());
        self::assertSame('2', $this->entries()[3]['parent']);
    }

    #[Test]
    public function aToManyAddKeepingBothParentsValidCommits(): void
    {
        $response = $this->handle('/bcParents/2/relationships/entries', 'POST', ['data' => [['type' => 'bcEntries', 'id' => '2']]]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha', 'beta'], BcScenario::$checked);
        self::assertSame('2', $this->entries()[2]['parent']);
    }

    #[Test]
    public function aToManyReplacementChecksTheFormerParentOfWhatItAddsAndWhatItDrops(): void
    {
        // Entry 1 leaves alpha for beta, and entry 3 leaves beta; entry 2 stays put.
        $response = $this->handle('/bcParents/2/relationships/entries', 'PATCH', ['data' => [['type' => 'bcEntries', 'id' => '1']]]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha', 'beta'], BcScenario::$checked);
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($errors[0]));
        self::assertSame(['1', '1', '2'], \array_column($this->entries(), 'parent'));
    }

    #[Test]
    public function aToManyInAnUpdateBodyChecksTheMembersFormerParent(): void
    {
        $response = $this->handle('/bcParents/2', 'PATCH', ['data' => ['type' => 'bcParents', 'id' => '2', 'relationships' => ['entries' => ['data' => [['type' => 'bcEntries', 'id' => '1'], ['type' => 'bcEntries', 'id' => '3']]]]]]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha', 'beta'], BcScenario::$checked);
        $errors = $this->errors($response);
        self::assertSame([['type' => 'bcParents', 'id' => '1'], ['type' => 'bcParents', 'id' => '2']], \array_map($this->metaResource(...), $errors));
        // Beta is the resource the request sent, so its error keeps its pointer.
        self::assertNull($this->pointer($errors[0]));
        self::assertSame('/data/relationships/entries', $this->pointer($errors[1]));
        self::assertSame('1', $this->entries()[1]['parent']);
    }

    #[Test]
    public function anAtomicToManyAddChecksTheMembersFormerParent(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'ref' => ['type' => 'bcParents', 'id' => '1', 'relationship' => 'entries'], 'data' => [['type' => 'bcEntries', 'id' => '3']]],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['beta', 'alpha'], BcScenario::$checked);
        self::assertSame(
            [['/atomic:operations/0', ['type' => 'bcParents', 'id' => '2']], ['/atomic:operations/0/data/relationships/entries', ['type' => 'bcParents', 'id' => '1']]],
            \array_map(fn(array $error): array => [$this->pointer($error), $this->metaResource($error)], $this->errors($response)),
        );
        self::assertSame('2', $this->entries()[3]['parent']);
    }

    #[Test]
    public function anAtomicToManyReplacementChecksTheFormerParentOfWhatItAddsAndWhatItDrops(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcParents', 'id' => '2', 'relationship' => 'entries'], 'data' => [['type' => 'bcEntries', 'id' => '1']]],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha', 'beta'], BcScenario::$checked);
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertSame('/atomic:operations/0', $this->pointer($errors[0]));
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($errors[0]));
        self::assertSame(['1', '1', '2'], \array_column($this->entries(), 'parent'));
    }

    #[Test]
    public function aBatchReportsFailuresInTheOrderTheirEntitiesJoined(): void
    {
        $response = $this->atomic([
            // Alpha loses its main entry.
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => $this->entry(id: '1', kind: 'side')['data']],
            // Beta's main entry moves to gamma, which is then valid.
            ['op' => 'add', 'ref' => ['type' => 'bcParents', 'id' => '3', 'relationship' => 'entries'], 'data' => [['type' => 'bcEntries', 'id' => '3']]],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha', 'beta', 'gamma'], BcScenario::$checked);
        // Each check sees the request of the operation that added its entity.
        self::assertSame(['/bcEntries/1', '/bcParents/3/relationships/entries', '/bcParents/3/relationships/entries'], BcScenario::$checkedPaths);
        self::assertSame(
            [
                ['ONE_MAIN_ENTRY', '/atomic:operations/0', ['type' => 'bcParents', 'id' => '1']],
                ['ONE_MAIN_ENTRY', '/atomic:operations/1', ['type' => 'bcParents', 'id' => '2']],
            ],
            \array_map(fn(array $error): array => [$error['code'] ?? null, $this->pointer($error), $this->metaResource($error)], $this->errors($response)),
        );
        self::assertSame(['main', 'side', 'main'], \array_column($this->entries(), 'kind'));
        self::assertSame(['1', '1', '2'], \array_column($this->entries(), 'parent'));
    }

    #[Test]
    public function aBatchBuildingAParentChecksItOnceAtTheEnd(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'bcParents', 'lid' => 'p', 'attributes' => ['name' => 'delta']]],
            ['op' => 'add', 'data' => $this->entry(kind: 'side', parentLid: 'p')['data']],
            ['op' => 'add', 'data' => $this->entry(kind: 'main', parentLid: 'p')['data']],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['delta'], BcScenario::$checked);
        self::assertSame(['alpha', 'beta', 'gamma', 'delta'], $this->parentNames());
    }

    #[Test]
    public function aBatchBuildingAnInvalidParentPointsAtItsAddAndNamesItsLid(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'bcParents', 'lid' => 'p', 'attributes' => ['name' => 'delta']]],
            ['op' => 'add', 'data' => $this->entry(kind: 'side', parentLid: 'p')['data']],
            ['op' => 'add', 'data' => $this->entry(kind: 'side', parentLid: 'p')['data']],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertSame(['pointer' => '/atomic:operations/0/data/relationships/entries'], $errors[0]['source'] ?? null);
        self::assertSame(['type' => 'bcParents', 'lid' => 'p'], $this->metaResource($errors[0]));
        self::assertSame(['alpha', 'beta', 'gamma'], $this->parentNames());
        self::assertCount(3, $this->entries());
    }

    #[Test]
    public function aBatchEditingOnlyChildrenPointsAtTheFirstOperationNamingTheParent(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '2'], 'data' => $this->entry(id: '2', label: 'renamed')['data']],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => $this->entry(id: '1', kind: 'side')['data']],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertSame(['pointer' => '/atomic:operations/0'], $errors[0]['source'] ?? null);
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($errors[0]));
        self::assertSame(['a', 'b', 'c'], \array_column($this->entries(), 'label'));
    }

    #[Test]
    public function aBatchMovingAChildChecksBothParents(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '3', 'relationship' => 'parent'], 'data' => ['type' => 'bcParents', 'id' => '1']],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['beta', 'alpha'], BcScenario::$checked);
        $errors = $this->errors($response);
        self::assertCount(2, $errors);
        self::assertSame(['pointer' => '/atomic:operations/0'], $errors[0]['source'] ?? null);
        self::assertSame(['type' => 'bcParents', 'id' => '2'], $this->metaResource($errors[0]));
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($errors[1]));
        self::assertSame('2', $this->entries()[3]['parent']);
    }

    #[Test]
    public function aBatchSkipsAParentItDeletes(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '2', 'relationship' => 'parent'], 'data' => ['type' => 'bcParents', 'id' => '3']],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '2', 'relationship' => 'parent'], 'data' => ['type' => 'bcParents', 'id' => '1']],
            ['op' => 'remove', 'ref' => ['type' => 'bcParents', 'id' => '3']],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha'], BcScenario::$checked);
        self::assertSame(['alpha', 'beta'], $this->parentNames());
    }

    #[Test]
    public function aBatchChecksAParentOnceHoweverOftenItIsNamed(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => $this->entry(id: '1', label: 'x')['data']],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '2'], 'data' => $this->entry(id: '2', label: 'y')['data']],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => $this->entry(id: '1', label: 'z')['data']],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha'], BcScenario::$checked);
        self::assertSame(['z', 'y', 'c'], \array_column($this->entries(), 'label'));
    }

    #[Test]
    public function aBatchReportsEveryFailure(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => $this->entry(id: '1', kind: 'side')['data']],
            ['op' => 'update', 'ref' => ['type' => 'bcParents', 'id' => '2'], 'data' => ['type' => 'bcParents', 'id' => '2', 'attributes' => ['name' => 'invalid']]],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '3'], 'data' => $this->entry(id: '3', kind: 'side')['data']],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->errors($response);
        self::assertSame(
            [
                ['ONE_MAIN_ENTRY', '/atomic:operations/0', ['type' => 'bcParents', 'id' => '1']],
                ['NAME_INVALID', '/atomic:operations/1/data/attributes/name', ['type' => 'bcParents', 'id' => '2']],
                ['ONE_MAIN_ENTRY', '/atomic:operations/1/data/relationships/entries', ['type' => 'bcParents', 'id' => '2']],
            ],
            \array_map(fn(array $error): array => [$error['code'] ?? null, $this->pointer($error), $this->metaResource($error)], $errors),
        );
        self::assertSame(['alpha', 'beta', 'gamma'], $this->parentNames());
        self::assertSame(['main', 'side', 'main'], \array_column($this->entries(), 'kind'));
    }

    #[Test]
    public function aWritingActionQueuesAnEntityAndRollsBackWhenItFails(): void
    {
        $response = $this->handle('/bcEntries/1/-actions/demote', 'POST');

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $errors = $this->errors($response);
        self::assertArrayNotHasKey('source', $errors[0]);
        self::assertSame(['type' => 'bcParents', 'id' => '1'], $this->metaResource($errors[0]));
        self::assertSame(['alpha'], BcScenario::$checked);
        self::assertSame('main', $this->entries()[1]['kind']);
    }

    #[Test]
    public function aBeforeHookQueuesAnEntity(): void
    {
        BcScenario::$nameParents = false;
        BcScenario::$queueFromHook = true;

        $response = $this->handle('/bcEntries/1', 'PATCH', $this->entry(id: '1', kind: 'side'));

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['alpha'], BcScenario::$checked);
        self::assertSame('main', $this->entries()[1]['kind']);
    }

    #[Test]
    public function aBeforeHookQueuesIntoTheBatch(): void
    {
        BcScenario::$nameParents = false;
        BcScenario::$queueFromHook = true;

        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '3'], 'data' => $this->entry(id: '3', label: 'x')['data']],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => $this->entry(id: '1', kind: 'side')['data']],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['beta', 'alpha'], BcScenario::$checked);
        $errors = $this->errors($response);
        self::assertCount(1, $errors);
        self::assertSame(['pointer' => '/atomic:operations/1'], $errors[0]['source'] ?? null);
        self::assertSame(['a', 'b', 'c'], \array_column($this->entries(), 'label'));
    }

    #[Test]
    public function withoutAnyoneNamingTheParentNothingIsChecked(): void
    {
        BcScenario::$nameParents = false;

        $response = $this->handle('/bcEntries/1', 'PATCH', $this->entry(id: '1', kind: 'side'));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([], BcScenario::$checked);
    }

    #[Test]
    public function anActionWithoutATransactionCannotQueueAnEntity(): void
    {
        $response = $this->handle('/bcEntries/1/-actions/peek');

        self::assertSame(500, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([], BcScenario::$checked);
        self::assertStringContainsString('A write left type "bcParents" to validate before commit, but it ran without a transaction', \implode("\n", BcScenario::$logged));
    }

    /**
     * @return array<string, mixed>
     */
    protected function entry(?string $id = null, ?string $kind = null, ?string $label = null, ?string $parent = null, ?string $parentLid = null): array
    {
        $attributes = \array_filter(['kind' => $kind, 'label' => $label], static fn(?string $value): bool => $value !== null);
        $data = ['type' => 'bcEntries'];
        if ($id !== null) {
            $data['id'] = $id;
        }
        if ($attributes !== []) {
            $data['attributes'] = $attributes;
        }
        if ($parent !== null) {
            $data['relationships'] = ['parent' => ['data' => ['type' => 'bcParents', 'id' => $parent]]];
        }
        if ($parentLid !== null) {
            $data['relationships'] = ['parent' => ['data' => ['type' => 'bcParents', 'lid' => $parentLid]]];
        }

        return ['data' => $data];
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    protected function atomic(array $operations): Response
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
     * Lets a store that caches loaded rows forget them, so a read after a write sees what was
     * stored.
     */
    protected function detachPersistedState(): void {}

    /**
     * @return list<array<array-key, mixed>>
     */
    private function errors(Response $response): array
    {
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);

        return \array_values(\array_filter($errors, '\is_array'));
    }

    /**
     * @param array<array-key, mixed> $error
     */
    private function pointer(array $error): mixed
    {
        $source = $error['source'] ?? null;

        return \is_array($source) ? $source['pointer'] ?? null : null;
    }

    /**
     * @param array<array-key, mixed> $error
     */
    private function metaResource(array $error): mixed
    {
        $meta = $error['meta'] ?? null;
        self::assertIsArray($meta);

        return $meta['resource'] ?? null;
    }

    /**
     * The stored entries by id, in storage order, with their kind, label and parent id.
     *
     * @return array<int|string, array{kind: mixed, label: mixed, parent: mixed}>
     */
    private function entries(): array
    {
        $entries = [];
        foreach ($this->resources('/bcEntries') as $id => $attributes) {
            $this->detachPersistedState();
            $linkage = $this->decode($this->handle('/bcEntries/' . $id . '/relationships/parent'))['data'] ?? null;
            $entries[$id] = ['kind' => $attributes['kind'] ?? null, 'label' => $attributes['label'] ?? null, 'parent' => \is_array($linkage) ? $linkage['id'] ?? null : null];
        }

        return $entries;
    }

    /**
     * @return list<mixed>
     */
    private function parentNames(): array
    {
        return \array_values(\array_column($this->resources('/bcParents'), 'name'));
    }

    /**
     * @return array<int|string, array<array-key, mixed>>
     */
    private function resources(string $path): array
    {
        $this->detachPersistedState();
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);

        $resources = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertIsString($resource['id'] ?? null);
            $attributes = $resource['attributes'] ?? [];
            self::assertIsArray($attributes);
            $resources[$resource['id']] = $attributes;
        }

        return $resources;
    }
}
