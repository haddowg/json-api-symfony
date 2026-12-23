<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

/**
 * Reads a decoded document by path, failing the test on a member that isn't there.
 *
 * @phpstan-require-extends JsonApiFunctionalTestCase
 */
trait ReadsDocuments
{
    /**
     * @return list<mixed>
     */
    protected function list(mixed $document, string ...$path): array
    {
        $list = $this->at($document, ...$path);
        self::assertIsArray($list);

        return \array_values($list);
    }

    protected function string(mixed $document, string ...$path): string
    {
        $value = $this->at($document, ...$path);
        self::assertIsString($value);

        return $value;
    }

    protected function at(mixed $document, string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($document, \implode('.', $path));
            self::assertArrayHasKey($key, $document, \implode('.', $path));
            $document = $document[$key];
        }

        return $document;
    }
}
