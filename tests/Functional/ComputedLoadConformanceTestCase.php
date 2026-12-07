<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad\ClCalls;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Computed relations whose targets a document reads past their id, run identically
 * against the in-memory provider ({@see InMemoryComputedLoadTest}) and the Doctrine
 * provider ({@see DoctrineComputedLoadTest}, which also counts the queries) over
 * {@see App\ComputedLoad\ClFixtures}.
 *
 * Each closure runs once per parent, its targets render with the identifier meta read
 * off them, a target with no row renders as none, and a scoped type keeps its scope.
 */
abstract class ComputedLoadConformanceTestCase extends JsonApiFunctionalTestCase
{
    /**
     * How many times a read runs each parent's closure: once, plus once more where the
     * provider reads every relation first ({@see InMemoryComputedLoadTest}).
     */
    protected function runsPerParent(): int
    {
        return 1;
    }

    protected function setUp(): void
    {
        ClCalls::reset();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ClCalls::reset();
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aComputedToOneRendersTheIdentifierMetaOfEachTarget(): void
    {
        $document = $this->document('/cl-imports?fields[cl-imports]=creator');

        $expected = [];
        foreach (\range(1, 6) as $id) {
            $expected[(string) $id] = ['type' => 'cl-users', 'id' => (string) $id, 'meta' => ['name' => 'User ' . $id]];
        }
        self::assertSame($expected, $this->linkageOf($document, 'creator'));
        self::assertSame(6 * $this->runsPerParent(), ClCalls::of('creator'));
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aReferenceWithNoRowRendersAsNull(): void
    {
        $document = $this->document('/cl-imports?fields[cl-imports]=author');

        self::assertSame([
            '1' => ['type' => 'cl-users', 'id' => '1', 'meta' => ['name' => 'User 1']],
            '2' => ['type' => 'cl-users', 'id' => '2', 'meta' => ['name' => 'User 2']],
            '3' => null,
            '4' => ['type' => 'cl-users', 'id' => '4', 'meta' => ['name' => 'User 4']],
            '5' => ['type' => 'cl-users', 'id' => '5', 'meta' => ['name' => 'User 5']],
            '6' => ['type' => 'cl-users', 'id' => '6', 'meta' => ['name' => 'User 6']],
        ], $this->linkageOf($document, 'author'));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function anIncludedReferenceWithNoRowRendersAsNull(): void
    {
        $document = $this->document('/cl-imports/3?include=author');

        self::assertNull($this->at($document, 'data', 'relationships', 'author', 'data'));
        self::assertSame([], $this->included($document));
        self::assertSame($this->runsPerParent(), ClCalls::of('author'));
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aLinkageOnlyRelationRendersEachTargetsId(): void
    {
        $document = $this->document('/cl-imports?fields[cl-imports]=watcher');

        $expected = [];
        foreach (\range(1, 6) as $id) {
            $expected[(string) $id] = ['type' => 'cl-users', 'id' => (string) $id];
        }
        self::assertSame($expected, $this->linkageOf($document, 'watcher'));
        self::assertSame(6 * $this->runsPerParent(), ClCalls::of('watcher'));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function anIncludedComputedToManyRendersItsMembersAndLeavesOutAMissingRow(): void
    {
        $document = $this->document('/cl-imports?include=reviewers&fields[cl-imports]=reviewers');

        self::assertSame([
            '1' => ['2', '3'],
            '2' => ['3', '4'],
            '3' => ['5'],
            '4' => [],
            '5' => ['1'],
            '6' => ['6', '2'],
        ], \array_map($this->memberIds(...), $this->linkageOf($document, 'reviewers')));
        self::assertSame(['cl-users:1', 'cl-users:2', 'cl-users:3', 'cl-users:4', 'cl-users:5', 'cl-users:6'], $this->included($document));
        self::assertSame('User 5', $this->includedAttribute($document, 'cl-users', '5', 'name'));
        self::assertSame(6 * $this->runsPerParent(), ClCalls::of('reviewers'));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aPaginatedComputedToManyCutsItsFirstPageAfterLeavingOutAMissingRow(): void
    {
        $document = $this->document('/cl-imports?include=pagedReviewers&fields[cl-imports]=pagedReviewers');

        self::assertSame([
            '1' => ['2'],
            '2' => ['3'],
            '3' => ['5'],
            '4' => [],
            '5' => ['1'],
            '6' => ['6'],
        ], \array_map($this->memberIds(...), $this->linkageOf($document, 'pagedReviewers')));
        self::assertSame(['cl-users:1', 'cl-users:2', 'cl-users:3', 'cl-users:5', 'cl-users:6'], $this->included($document));
        self::assertSame(6 * $this->runsPerParent(), ClCalls::of('pagedReviewers'));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function aNestedComputedRelationRendersItsTargets(): void
    {
        $document = $this->document('/cl-imports?include=folder.owner&fields[cl-imports]=folder');

        self::assertSame(['cl-folders:1', 'cl-folders:2', 'cl-folders:3', 'cl-users:1', 'cl-users:2', 'cl-users:3'], $this->included($document));
        foreach (['1', '2', '3'] as $id) {
            self::assertSame('User ' . $id, $this->includedAttribute($document, 'cl-users', $id, 'name'));
            self::assertSame(['type' => 'cl-users', 'id' => $id], $this->includedRelationship($document, 'cl-folders', $id, 'owner'));
        }
        self::assertSame(3, ClCalls::of('owner'));
    }

    #[Test]
    #[Group('spec:resource-linkage')]
    public function aScopedTypeStillHidesItsTargets(): void
    {
        $document = $this->document('/cl-imports?fields[cl-imports]=team');

        self::assertSame([
            '1' => ['type' => 'cl-teams', 'id' => '1', 'meta' => ['name' => 'Team 1']],
            '2' => null,
            '3' => ['type' => 'cl-teams', 'id' => '3', 'meta' => ['name' => 'Team 3']],
            '4' => ['type' => 'cl-teams', 'id' => '1', 'meta' => ['name' => 'Team 1']],
            '5' => ['type' => 'cl-teams', 'id' => '3', 'meta' => ['name' => 'Team 3']],
            '6' => null,
        ], $this->linkageOf($document, 'team'));
        self::assertSame(6 * $this->runsPerParent(), ClCalls::of('team'));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function eachClosureRunsOncePerParent(): void
    {
        $this->document('/cl-imports?include=creator,author,watcher,reviewers,team,folder.owner');

        foreach (['creator', 'author', 'watcher', 'reviewers', 'team'] as $relation) {
            self::assertSame(6 * $this->runsPerParent(), ClCalls::of($relation), $relation);
        }
        self::assertSame(3, ClCalls::of('owner'));
    }

    /**
     * Each import's linkage `data` for `$relation`, keyed by import id.
     *
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    protected function linkageOf(array $document, string $relation): array
    {
        $data = $document['data'] ?? null;
        self::assertIsArray($data);

        $linkage = [];
        foreach (\array_is_list($data) ? $data : [$data] as $resource) {
            $id = $this->at($resource, 'id');
            self::assertIsString($id);
            $relationship = $this->at($resource, 'relationships', $relation);
            self::assertIsArray($relationship, 'import ' . $id);
            self::assertArrayHasKey('data', $relationship, 'import ' . $id);
            $linkage[$id] = $relationship['data'];
        }

        return $linkage;
    }

    /**
     * The ids of a to-many linkage's members.
     *
     * @return list<string>
     */
    protected function memberIds(mixed $members): array
    {
        self::assertIsList($members);

        $ids = [];
        foreach ($members as $member) {
            $id = $this->at($member, 'id');
            self::assertIsString($id);
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * The `type:id` of every included resource, sorted.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    protected function included(array $document): array
    {
        $included = $document['included'] ?? [];
        self::assertIsArray($included);

        $members = [];
        foreach ($included as $resource) {
            $type = $this->at($resource, 'type');
            $id = $this->at($resource, 'id');
            self::assertIsString($type);
            self::assertIsString($id);
            $members[] = $type . ':' . $id;
        }
        \sort($members);

        return $members;
    }

    /**
     * @param array<string, mixed> $document
     */
    protected function includedAttribute(array $document, string $type, string $id, string $attribute): mixed
    {
        return $this->at($this->includedResource($document, $type, $id), 'attributes', $attribute);
    }

    /**
     * @param array<string, mixed> $document
     */
    protected function includedRelationship(array $document, string $type, string $id, string $relation): mixed
    {
        return $this->at($this->includedResource($document, $type, $id), 'relationships', $relation, 'data');
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private function includedResource(array $document, string $type, string $id): array
    {
        foreach (\is_array($document['included'] ?? null) ? $document['included'] : [] as $resource) {
            if (\is_array($resource) && ($resource['type'] ?? null) === $type && ($resource['id'] ?? null) === $id) {
                /** @var array<string, mixed> $resource */
                return $resource;
            }
        }

        self::fail(\sprintf('%s:%s is not included.', $type, $id));
    }

    /**
     * The decoded `200` document `$path` answers.
     *
     * @return array<string, mixed>
     */
    protected function document(string $path): array
    {
        $response = $this->handle($path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->decode($response);
    }

    /**
     * The value at `$keys` inside a decoded document, `null` when any level is missing.
     */
    protected function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }
}
