<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * `json_api.reject_read_only_relationships`: the default server, and `inherits` after it,
 * answer a create or update that sends a relationship the client cannot write with a 403
 * naming each one, before validation and before the relation's replace guard. `lax` turns
 * the switch off and keeps ignoring such relationships. Notes 1 to 3 are seeded, note 3 a
 * child of note 1.
 */
abstract class ReadOnlyRelationshipRejectionConformanceTestCase extends JsonApiFunctionalTestCase
{
    private const CODE = 'RELATIONSHIP_WRITE_PROHIBITED';

    #[Test]
    public function aServerWithTheSwitchOffIgnoresAReadOnlyRelationship(): void
    {
        $response = $this->create('/lax', ['title' => 'Hello'], ['owner' => $this->toOne('2')]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertNull($this->partnerOf('/lax', $this->idOf($response)));
    }

    #[Test]
    public function aCreateRejectsEveryRelationshipThatIsReadOnlyOnCreate(): void
    {
        $response = $this->create('', ['title' => 'Hello'], [
            'partner' => $this->toOne('2'),
            'reviewer' => $this->toOne('2'),
            'origin' => $this->toOne('2'),
            'owner' => $this->toOne('2'),
        ]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            [[self::CODE, '/data/relationships/owner'], [self::CODE, '/data/relationships/reviewer']],
            $this->errors($response),
        );
        self::assertCount(3, $this->notes());
        // The same bytes the other adapter answers.
        self::assertSame(
            '{"errors":[{"status":"403","code":"RELATIONSHIP_WRITE_PROHIBITED","title":"Relationship write is prohibited","detail":"Relationship \'owner\' cannot be written in this request!","source":{"pointer":"\\/data\\/relationships\\/owner"}},'
            . '{"status":"403","code":"RELATIONSHIP_WRITE_PROHIBITED","title":"Relationship write is prohibited","detail":"Relationship \'reviewer\' cannot be written in this request!","source":{"pointer":"\\/data\\/relationships\\/reviewer"}}],"jsonapi":{"version":"1.1"}}',
            $response->getContent(),
        );
    }

    #[Test]
    public function aCreateWritesARelationshipThatIsReadOnlyOnUpdateOnly(): void
    {
        $response = $this->create('', ['title' => 'Hello'], ['origin' => $this->toOne('2')]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('2', $this->partnerOf('', $this->idOf($response)));
    }

    #[Test]
    public function anUpdateRejectsARelationshipThatIsReadOnlyOnUpdate(): void
    {
        $response = $this->update('', '1', ['title' => 'Changed'], ['origin' => $this->toOne('2'), 'owner' => $this->toOne('2')]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            [[self::CODE, '/data/relationships/origin'], [self::CODE, '/data/relationships/owner']],
            $this->errors($response),
        );
        self::assertNull($this->partnerOf('', '1'));
        self::assertSame('First', $this->titleOf('1'));
    }

    #[Test]
    public function anUpdateWritesARelationshipThatIsReadOnlyOnCreateOnly(): void
    {
        $response = $this->update('', '1', [], ['reviewer' => $this->toOne('2')]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('2', $this->partnerOf('', '1'));
    }

    #[Test]
    public function aPredicateDecidesPerRequest(): void
    {
        $body = ['data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Hello'], 'relationships' => ['sponsor' => $this->toOne('2')]]];

        $locked = $this->handle('/roNotes', 'POST', $body, ['HTTP_X_LOCKED' => '1']);
        self::assertSame(403, $locked->getStatusCode(), (string) $locked->getContent());
        self::assertSame([[self::CODE, '/data/relationships/sponsor']], $this->errors($locked));

        $open = $this->handle('/roNotes', 'POST', $body);
        self::assertSame(201, $open->getStatusCode(), (string) $open->getContent());
        self::assertSame('2', $this->partnerOf('', $this->idOf($open)));
    }

    #[Test]
    public function aHiddenReadOnlyRelationshipIsIgnored(): void
    {
        $response = $this->create('', ['title' => 'Hello'], ['secret' => $this->toOne('2')]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertNull($this->partnerOf('', $this->idOf($response)));
    }

    #[Test]
    public function theRejectionWinsOverAValidationFailure(): void
    {
        $invalid = $this->create('', ['title' => 'x'], []);
        self::assertSame(422, $invalid->getStatusCode(), (string) $invalid->getContent());

        $response = $this->create('', ['title' => 'x'], ['owner' => $this->toOne('2')]);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/data/relationships/owner']], $this->errors($response));
    }

    #[Test]
    public function theRejectionWinsOverTheReplaceGuard(): void
    {
        $response = $this->update('', '1', [], ['lockedChildren' => ['data' => []]]);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/data/relationships/lockedChildren']], $this->errors($response));

        // A relation the request may write still reaches its replace guard.
        $writable = $this->update('', '1', [], ['children' => ['data' => []]]);
        self::assertSame(403, $writable->getStatusCode(), (string) $writable->getContent());
        self::assertSame([['FULL_REPLACEMENT_PROHIBITED', '/data/relationships/children']], $this->errors($writable));
    }

    #[Test]
    public function aServerWithTheSwitchOffSkipsTheRelationshipBeforeItsReplaceGuard(): void
    {
        $response = $this->update('/lax', '1', [], ['lockedChildren' => ['data' => []]]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $children = $this->member($this->decode($this->handle('/lax/roNotes/1/relationships/children')), 'data');
        self::assertSame([['type' => 'roNotes', 'id' => '3']], $children);
    }

    #[Test]
    public function aReadOnlyAttributeIsStillIgnored(): void
    {
        $response = $this->create('', ['title' => 'Hello', 'author' => 'mallory'], []);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('system', $this->member($this->decode($response), 'data', 'attributes', 'author'));
    }

    #[Test]
    public function aBodyOffendingBothWaysAnswersWithItsAttributeErrors(): void
    {
        $response = $this->create('/both', ['title' => 'Hello', 'author' => 'mallory'], ['owner' => $this->toOne('2')]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([['ATTRIBUTE_WRITE_PROHIBITED', '/data/attributes/author']], $this->errors($response));

        // Without the attribute the same server names the relationship.
        $response = $this->create('/both', ['title' => 'Hello'], ['owner' => $this->toOne('2')]);
        self::assertSame([[self::CODE, '/data/relationships/owner']], $this->errors($response));
    }

    #[Test]
    public function aNamedServerInheritsTheSwitch(): void
    {
        $response = $this->create('/inherits', ['title' => 'Hello'], ['owner' => $this->toOne('2')]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/data/relationships/owner']], $this->errors($response));
    }

    #[Test]
    public function anActionTakingADocumentRejectsItsReadOnlyRelationships(): void
    {
        $created = ['data' => ['type' => 'roNotes', 'attributes' => ['title' => 'x'], 'relationships' => ['owner' => $this->toOne('2'), 'reviewer' => $this->toOne('2')]]];
        $response = $this->handle('/roNotes/-actions/draft', 'POST', $created);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            [[self::CODE, '/data/relationships/owner'], [self::CODE, '/data/relationships/reviewer']],
            $this->errors($response),
        );

        // A PATCH is judged as an update.
        $updated = ['data' => ['type' => 'roNotes', 'id' => '1', 'attributes' => ['title' => 'Hello'], 'relationships' => ['origin' => $this->toOne('2')]]];
        $response = $this->handle('/roNotes/-actions/draft', 'PATCH', $updated);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/data/relationships/origin']], $this->errors($response));

        $lax = $this->handle('/lax/roNotes/-actions/draft', 'POST', ['data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Hello'], 'relationships' => ['owner' => $this->toOne('2')]]]);
        self::assertSame(200, $lax->getStatusCode(), (string) $lax->getContent());
    }

    #[Test]
    public function anAtomicBatchRejectsTheOperationAndPointsAtIt(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Batch']]],
            ['op' => 'update', 'ref' => ['type' => 'roNotes', 'id' => '1'], 'data' => ['type' => 'roNotes', 'id' => '1', 'relationships' => ['origin' => $this->toOne('2'), 'owner' => $this->toOne('2')]]],
        ]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(
            [[self::CODE, '/atomic:operations/1/data/relationships/origin'], [self::CODE, '/atomic:operations/1/data/relationships/owner']],
            $this->errors($response),
        );
        // The batch rolled back its first operation.
        self::assertCount(3, $this->notes());
    }

    #[Test]
    public function anAtomicAddIsJudgedAsACreate(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Batch'], 'relationships' => ['origin' => $this->toOne('2'), 'reviewer' => $this->toOne('2')]]],
        ]);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([[self::CODE, '/atomic:operations/0/data/relationships/reviewer']], $this->errors($response));
    }

    #[Test]
    public function aPredicateDecidesPerRequestInsideAnAtomicBatch(): void
    {
        $operations = [
            ['op' => 'add', 'data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Batch'], 'relationships' => ['sponsor' => $this->toOne('2')]]],
        ];

        $locked = $this->atomic($operations, ['HTTP_X_LOCKED' => '1']);
        self::assertSame(403, $locked->getStatusCode(), (string) $locked->getContent());
        self::assertSame([[self::CODE, '/atomic:operations/0/data/relationships/sponsor']], $this->errors($locked));

        $open = $this->atomic($operations);
        self::assertSame(200, $open->getStatusCode(), (string) $open->getContent());
        self::assertCount(4, $this->notes());
    }

    #[Test]
    public function onlyAnOptedInDocumentListsTheRejectionError(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);

        self::assertStringContainsString(self::CODE, $factory->forServer('default')->toJsonString());
        self::assertStringContainsString(self::CODE, $factory->forServer('inherits')->toJsonString());
        self::assertStringNotContainsString(self::CODE, $factory->forServer('lax')->toJsonString());
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     */
    private function create(string $mount, array $attributes, array $relationships): Response
    {
        $data = ['type' => 'roNotes', 'attributes' => $attributes];
        if ($relationships !== []) {
            $data['relationships'] = $relationships;
        }

        return $this->handle($mount . '/roNotes', 'POST', ['data' => $data]);
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     */
    private function update(string $mount, string $id, array $attributes, array $relationships): Response
    {
        $data = ['type' => 'roNotes', 'id' => $id, 'relationships' => $relationships];
        if ($attributes !== []) {
            $data['attributes'] = $attributes;
        }

        return $this->handle($mount . '/roNotes/' . $id, 'PATCH', ['data' => $data]);
    }

    /**
     * @param list<array<string, mixed>> $operations
     * @param array<string, string>      $server
     */
    private function atomic(array $operations, array $server = []): Response
    {
        $kernel = static::$kernel;
        self::assertNotNull($kernel);

        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        $request = Request::create('/operations', 'POST', server: $server + [
            'CONTENT_TYPE' => $ext,
            'HTTP_ACCEPT' => $ext,
        ], content: \json_encode(['atomic:operations' => $operations], \JSON_THROW_ON_ERROR));
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
        $this->restoreHandlers();

        return $response;
    }

    /**
     * @return array{data: array{type: string, id: string}}
     */
    private function toOne(string $id): array
    {
        return ['data' => ['type' => 'roNotes', 'id' => $id]];
    }

    private function idOf(Response $response): string
    {
        $id = $this->member($this->decode($response), 'data', 'id');
        self::assertIsString($id);

        return $id;
    }

    private function partnerOf(string $mount, string $id): ?string
    {
        $partner = $this->member($this->decode($this->handle($mount . '/roNotes/' . $id . '/relationships/partner')), 'data', 'id');
        self::assertTrue($partner === null || \is_string($partner));

        return $partner;
    }

    private function titleOf(string $id): mixed
    {
        return $this->member($this->decode($this->handle('/roNotes/' . $id)), 'data', 'attributes', 'title');
    }

    /**
     * @return array<mixed>
     */
    private function notes(): array
    {
        $notes = $this->member($this->decode($this->handle('/roNotes')), 'data');
        self::assertIsArray($notes);

        return $notes;
    }

    /**
     * @return list<array{0: mixed, 1: mixed}>
     */
    private function errors(Response $response): array
    {
        $errors = $this->member($this->decode($response), 'errors');
        self::assertIsArray($errors);

        $out = [];
        foreach ($errors as $error) {
            self::assertIsArray($error);
            $out[] = [$error['code'] ?? null, $this->member($error, 'source', 'pointer')];
        }
        \usort($out, static fn(array $a, array $b): int => \strcmp((string) \json_encode($a), (string) \json_encode($b)));

        return $out;
    }

    /**
     * @param array<mixed> $document
     */
    private function member(array $document, int|string ...$keys): mixed
    {
        $value = $document;
        foreach ($keys as $key) {
            if (!\is_array($value)) {
                return null;
            }
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
