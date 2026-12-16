<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A rule declared inside `onUpdate()` narrows what an update may send, so it judges a
 * value the request sends and never the stored value of a member the request left out.
 * Task 1 stores a value outside every such rule. Rules that read more than their own
 * member keep seeing the stored values: a comparison with another field and a `when()`.
 * The same assertions run on the in-memory and Doctrine kernels.
 */
abstract class WriteNarrowingConformanceTestCase extends JsonApiFunctionalTestCase
{
    #[Test]
    #[Group('crud:update')]
    public function anUpdateSendingOnlyOtherAttributesLeavesTheStoredValuesUnjudged(): void
    {
        $response = $this->patch(['label' => 'Renamed']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $attributes = $this->attributes($response);
        self::assertSame('Renamed', $attributes['label'] ?? null);
        self::assertSame('completed', $attributes['state'] ?? null);
        self::assertSame(9, $attributes['priority'] ?? null);
        self::assertSame('', $attributes['note'] ?? null);
        self::assertSame('LEGACY-01', $attributes['code'] ?? null);
        self::assertSame(['one', 'two', 'three'], $attributes['tags'] ?? null);
        self::assertSame(['mode' => 'legacy', 'size' => 3], $attributes['window'] ?? null);
        self::assertSame(['kind' => 'wait', 'seconds' => 600], $attributes['step'] ?? null);
        self::assertSame(['phone' => '555 0100'], $attributes['contact'] ?? null);
    }

    #[Test]
    #[Group('crud:update')]
    public function anUpdateSendingAValueTheNarrowingAllowsIsAccepted(): void
    {
        $response = $this->patch(['state' => 'cancelled']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('cancelled', $this->attributes($response)['state'] ?? null);
    }

    #[Test]
    #[Group('crud:update')]
    #[Group('spec:errors')]
    public function anUpdateSendingAValueOutsideTheNarrowingIsRefusedAtThatMember(): void
    {
        $cases = [
            'state' => ['completed', 'The value you selected is not a valid choice.'],
            'note' => ['', 'This value should not be blank.'],
            'slug' => ['gamma', 'The value you selected is not a valid choice.'],
            'tags' => [['one', 'two', 'three'], 'This collection should contain 2 elements or less.'],
        ];

        foreach ($cases as $name => [$value, $detail]) {
            $response = $this->patch([$name => $value]);

            self::assertSame(422, $response->getStatusCode(), $name . ': ' . $response->getContent());
            self::assertSame([['/data/attributes/' . $name, $detail]], $this->errors($response), $name);
        }

        // Both rules of one member report.
        $response = $this->patch(['code' => 'LEGACY-01']);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['/data/attributes/code', '/data/attributes/code'], \array_column($this->errors($response), 0));

        // Sending priority also brings in the comparison the stored ceiling declares with it.
        $response = $this->patch(['priority' => 9]);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['/data/attributes/priority', '/data/attributes/ceiling'], \array_column($this->errors($response), 0));
    }

    #[Test]
    #[Group('crud:update')]
    public function aNestedMemberIsJudgedOnlyWhenItsObjectIsSent(): void
    {
        // The object replaces the stored one, so every member it carries was sent.
        $sent = $this->patch(['window' => ['mode' => 'legacy', 'size' => 4]]);
        self::assertSame(422, $sent->getStatusCode(), (string) $sent->getContent());
        self::assertSame(['/data/attributes/window/mode'], \array_column($this->errors($sent), 0));

        $allowed = $this->patch(['window' => ['mode' => 'auto', 'size' => 4]]);
        self::assertSame(200, $allowed->getStatusCode(), (string) $allowed->getContent());

        // A member the sent object leaves out is not judged either.
        $partial = $this->patch(['window' => ['size' => 5]]);
        self::assertSame(200, $partial->getStatusCode(), (string) $partial->getContent());
    }

    #[Test]
    #[Group('crud:update')]
    public function aUnionVariantsMemberAndASchemaAreJudgedOnlyWhenSent(): void
    {
        // The stored step and contact are outside their update rules, and the first test
        // shows an update leaving them out passes.
        $step = $this->patch(['step' => ['kind' => 'wait', 'seconds' => 600]]);
        self::assertSame(422, $step->getStatusCode(), (string) $step->getContent());
        self::assertSame(['/data/attributes/step/seconds'], \array_column($this->errors($step), 0));

        $contact = $this->patch(['contact' => ['phone' => '555 0100']]);
        self::assertSame(422, $contact->getStatusCode(), (string) $contact->getContent());
        self::assertSame(['/data/attributes/contact'], \array_column($this->errors($contact), 0));

        $allowed = $this->patch(['step' => ['kind' => 'wait', 'seconds' => 30], 'contact' => ['address' => 'ops@example.test']]);
        self::assertSame(200, $allowed->getStatusCode(), (string) $allowed->getContent());
    }

    #[Test]
    #[Group('crud:update')]
    public function aComparisonDeclaredForUpdatesStillReadsTheStoredSibling(): void
    {
        // ceiling >= priority. The stored ceiling of 3 is below a priority the request sets to 4.
        $sibling = $this->patch(['priority' => 4]);
        self::assertSame(422, $sibling->getStatusCode(), (string) $sibling->getContent());
        self::assertSame(['/data/attributes/ceiling'], \array_column($this->errors($sibling), 0));

        // A ceiling the request sends is compared with the stored priority of 9.
        $below = $this->patch(['ceiling' => 4]);
        self::assertSame(422, $below->getStatusCode(), (string) $below->getContent());
        self::assertSame(['/data/attributes/ceiling'], \array_column($this->errors($below), 0));

        $above = $this->patch(['ceiling' => 10]);
        self::assertSame(200, $above->getStatusCode(), (string) $above->getContent());
    }

    #[Test]
    #[Group('crud:update')]
    public function aConditionalRuleDeclaredForUpdatesStillJudgesTheStoredValue(): void
    {
        $response = $this->patch(['label' => 'Audited']);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['/data/attributes/reason'], \array_column($this->errors($response), 0));
    }

    #[Test]
    #[Group('crud:update')]
    public function aFillHookReceivesOnlyAValueTheNarrowingAllowed(): void
    {
        $response = $this->patch(['slug' => 'beta']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('filled-beta', $this->attributes($response)['slug'] ?? null);

        // The hook's own value is outside the narrowing, and a later update leaves it alone.
        $later = $this->patch(['label' => 'Renamed']);
        self::assertSame(200, $later->getStatusCode(), (string) $later->getContent());
    }

    #[Test]
    #[Group('crud:update')]
    public function aRelationsUpdateRulesJudgeOnlyALinkageTheRequestSends(): void
    {
        // Task 1 has two watchers and no parent, and the update sends neither relation.
        $omitted = $this->patch(['label' => 'Renamed']);
        self::assertSame(200, $omitted->getStatusCode(), (string) $omitted->getContent());

        $tooMany = $this->patch([], relationships: ['watchers' => ['data' => [['type' => 'wn-tasks', 'id' => '2'], ['type' => 'wn-tasks', 'id' => '3']]]]);
        self::assertSame(422, $tooMany->getStatusCode(), (string) $tooMany->getContent());
        self::assertSame(['/data/relationships/watchers/data'], \array_column($this->errors($tooMany), 0));

        $cleared = $this->patch([], relationships: ['parent' => ['data' => null]]);
        self::assertSame(422, $cleared->getStatusCode(), (string) $cleared->getContent());
        self::assertSame(['/data/relationships/parent/data'], \array_column($this->errors($cleared), 0));
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anAtomicUpdateFollowsTheSameRule(): void
    {
        $omitted = $this->atomic([['op' => 'update', 'ref' => ['type' => 'wn-tasks', 'id' => '1'], 'data' => ['type' => 'wn-tasks', 'id' => '1', 'attributes' => ['label' => 'Renamed']]]]);
        self::assertSame(200, $omitted->getStatusCode(), (string) $omitted->getContent());

        $sent = $this->atomic([['op' => 'update', 'ref' => ['type' => 'wn-tasks', 'id' => '1'], 'data' => ['type' => 'wn-tasks', 'id' => '1', 'attributes' => ['state' => 'running']]]]);
        self::assertSame(422, $sent->getStatusCode(), (string) $sent->getContent());
        self::assertSame(['/atomic:operations/0/data/attributes/state'], \array_column($this->errors($sent), 0));
    }

    #[Test]
    #[Group('openapi')]
    public function theDocumentNarrowsOnlyTheUpdateBody(): void
    {
        $factory = static::getContainer()->get(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $document = $factory->forServer(null)->toArray();
        $schemas = \is_array($document['components'] ?? null) ? ($document['components']['schemas'] ?? null) : null;
        self::assertIsArray($schemas);

        // A read renders any case, and an update body may leave every member out.
        $read = $schemas['WnTasksAttributes'] ?? null;
        self::assertIsArray($read);
        self::assertIsArray($read['properties'] ?? null);
        self::assertSame(['type' => 'string', 'allOf' => [['$ref' => '#/components/schemas/WnState']]], $read['properties']['state'] ?? null);

        $update = $schemas['WnTasksUpdateAttributes'] ?? null;
        self::assertIsArray($update);
        self::assertIsArray($update['properties'] ?? null);
        $state = $update['properties']['state'] ?? null;
        self::assertIsArray($state);
        self::assertSame(['cancelled', 'queued'], $state['enum'] ?? null);
        self::assertArrayNotHasKey('required', $update);
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     */
    private function patch(array $attributes, array $relationships = []): Response
    {
        $data = ['type' => 'wn-tasks', 'id' => '1'];
        if ($attributes !== []) {
            $data['attributes'] = $attributes;
        }
        if ($relationships !== []) {
            $data['relationships'] = $relationships;
        }

        return $this->handle('/wn-tasks/1', 'PATCH', ['data' => $data]);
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
     * @return array<array-key, mixed>
     */
    private function attributes(Response $response): array
    {
        $data = $this->decode($response)['data'] ?? null;
        self::assertIsArray($data);
        $attributes = $data['attributes'] ?? null;
        self::assertIsArray($attributes);

        return $attributes;
    }

    /**
     * Each error's pointer and detail.
     *
     * @return list<array{mixed, mixed}>
     */
    private function errors(Response $response): array
    {
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors);

        $pairs = [];
        foreach ($errors as $error) {
            self::assertIsArray($error);
            $source = $error['source'] ?? null;
            $pairs[] = [\is_array($source) ? ($source['pointer'] ?? null) : null, $error['detail'] ?? null];
        }

        return $pairs;
    }
}
