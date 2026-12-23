<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApiBundle\Tests\Functional\App\FieldDefaults\BeforeCreateRecorder;
use haddowg\JsonApiBundle\Tests\Functional\App\FieldDefaults\FieldDefaultsKernel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * A field's `default()` reaches every create path: the endpoint, an atomic add and an
 * action's input. It is in place before validation and the hooks run.
 */
#[Group('spec:creating-resources')]
final class FieldDefaultsTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return FieldDefaultsKernel::class;
    }

    #[Test]
    public function aCreateStoresTheDefaultsOfWhatItLeavesOut(): void
    {
        [$status, $body] = $this->send('POST', '/broadcasts', $this->broadcast(['label' => 'Launch']), ['X-Role' => 'admin']);

        self::assertSame(201, $status, (string) \json_encode($body));
        self::assertFalse($this->attribute($body, 'public'));
        self::assertSame('2024-01-01', $this->attribute($body, 'opensOn'));
        self::assertNull($this->attribute($body, 'closesOn'));
        $embargoed = $this->attribute($body, 'embargoedAt');
        self::assertIsString($embargoed);
        self::assertSame(\strtotime('2024-01-01T12:00:00+05:00'), \strtotime($embargoed));
    }

    #[Test]
    public function aSentValueWinsOverTheDefault(): void
    {
        [$status, $body] = $this->send('POST', '/broadcasts', $this->broadcast(['label' => 'Launch', 'public' => true]), ['X-Role' => 'admin']);

        self::assertSame(201, $status);
        self::assertTrue($this->attribute($body, 'public'));
    }

    #[Test]
    public function aCallerWhoMayNotWriteTheFieldStoresItsDefault(): void
    {
        [$status, $body] = $this->send('POST', '/broadcasts', $this->broadcast(['label' => 'Launch', 'public' => true]));

        self::assertSame(201, $status);
        self::assertFalse($this->attribute($body, 'public'));
        $embargoed = $this->attribute($body, 'embargoedAt');
        self::assertIsString($embargoed);
        self::assertSame(\strtotime('2024-01-01T12:00:00+05:00'), \strtotime($embargoed));
    }

    #[Test]
    public function aServerRefusingReadOnlyAttributesRefusesOnlyTheOnesSent(): void
    {
        [$status, $body] = $this->send('POST', '/strict/broadcasts', $this->broadcast(['label' => 'Launch']));
        self::assertSame(201, $status, (string) \json_encode($body));
        self::assertFalse($this->attribute($body, 'public'));

        [$status] = $this->send('POST', '/strict/broadcasts', $this->broadcast(['label' => 'Launch', 'public' => true]));
        self::assertSame(403, $status);
    }

    #[Test]
    public function aComparisonSeesTheDefault(): void
    {
        [$status, $body] = $this->send('POST', '/broadcasts', $this->broadcast(['label' => 'Launch', 'closesOn' => '2023-06-01']));

        self::assertSame(422, $status);
        self::assertSame('/data/attributes/closesOn', $this->at($body, 'errors', 0, 'source', 'pointer'));
    }

    #[Test]
    public function theHookRequestCarriesTheDefaults(): void
    {
        $this->send('POST', '/broadcasts', $this->broadcast(['label' => 'Launch']), ['X-Role' => 'admin']);

        self::assertFalse(BeforeCreateRecorder::$attributes['public'] ?? null);
        self::assertSame('2024-01-01', BeforeCreateRecorder::$attributes['opensOn'] ?? null);
    }

    #[Test]
    public function anUpdateTakesNoDefault(): void
    {
        [, $created] = $this->send('POST', '/broadcasts', $this->broadcast(['label' => 'Launch', 'public' => true, 'opensOn' => '2025-05-05']), ['X-Role' => 'admin']);
        $id = $this->at($created, 'data', 'id');
        self::assertIsString($id);

        [$status, $body] = $this->send('PATCH', '/broadcasts/' . $id, ['data' => ['type' => 'broadcasts', 'id' => $id, 'attributes' => ['label' => 'Relaunch']]], ['X-Role' => 'admin']);

        self::assertSame(200, $status);
        self::assertTrue($this->attribute($body, 'public'));
        self::assertSame('2025-05-05', $this->attribute($body, 'opensOn'));
    }

    #[Test]
    public function anAtomicAddStoresTheDefaults(): void
    {
        $atomic = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        [$status, $body] = $this->send('POST', '/operations', ['atomic:operations' => [
            ['op' => 'add', 'data' => ['type' => 'broadcasts', 'attributes' => ['label' => 'Launch']]],
        ]], ['X-Role' => 'admin', 'Accept' => $atomic, 'Content-Type' => $atomic]);

        self::assertSame(200, $status, (string) \json_encode($body));
        self::assertFalse($this->at($body, 'atomic:results', 0, 'data', 'attributes', 'public'));
    }

    #[Test]
    public function anActionInputTakesTheDefaultsWhateverItsMethod(): void
    {
        foreach (['POST' => [], 'PATCH' => ['id' => '1']] as $method => $id) {
            [$status, $body] = $this->send($method, '/broadcasts/-actions/draft', ['data' => ['type' => 'broadcasts', 'attributes' => ['label' => 'Launch']] + $id], ['X-Role' => 'admin']);

            self::assertSame(200, $status, (string) \json_encode($body));
            self::assertSame(['public' => false, 'opensOn' => '2024-01-01'], $body['meta'] ?? null);
        }
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private function broadcast(array $attributes): array
    {
        return ['data' => ['type' => 'broadcasts', 'attributes' => $attributes]];
    }

    private function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param array<mixed> $body
     */
    private function attribute(array $body, string $name): mixed
    {
        return $this->at($body, 'data', 'attributes', $name);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     *
     * @return array{int, array<mixed>}
     */
    private function send(string $method, string $path, array $body, array $headers = []): array
    {
        $contentType = $headers['Content-Type'] ?? 'application/vnd.api+json';
        unset($headers['Content-Type']);
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . \strtoupper(\strtr($name, '-', '_'))] = $value;
        }
        $response = $this->handleRaw($path, (string) \json_encode($body), $contentType, $method, $server);

        return [$response->getStatusCode(), $this->decode($response)];
    }
}
