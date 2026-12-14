<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

/**
 * Asserts that an array, `filter[<key>][]=…` or `filter[<key>][name]=…`, sent to a filter
 * taking a single value is one `400 FILTER_VALUE_INVALID` at `filter[<key>]`.
 *
 * @phpstan-require-extends JsonApiFunctionalTestCase
 */
trait RefusesListForSingleValueFilter
{
    private function assertListRefused(string $path, string $query, string $key): void
    {
        $response = $this->handle($path . '?' . $query);

        self::assertSame(400, $response->getStatusCode(), $query . ': ' . $response->getContent());
        $errors = $this->decode($response)['errors'] ?? null;
        self::assertIsArray($errors, $query);
        self::assertCount(1, $errors, $query . ': ' . $response->getContent());
        $error = $errors[0] ?? null;
        self::assertIsArray($error, $query);
        self::assertSame('FILTER_VALUE_INVALID', $error['code'] ?? null, $query);
        self::assertSame('400', $error['status'] ?? null, $query);
        self::assertSame(\sprintf('filter[%s] takes a single value.', $key), $error['detail'] ?? null, $query);
        self::assertSame(['parameter' => \sprintf('filter[%s]', $key)], $error['source'] ?? null, $query);
    }
}
