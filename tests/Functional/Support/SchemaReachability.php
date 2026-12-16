<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\Support;

use haddowg\JsonApi\OpenApi\ComponentNaming;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\OperationEnumerator;

/**
 * Walks a built OpenAPI document on its own terms: which schema components does nothing
 * reach, starting from everything outside `components.schemas`, the error catalogue and
 * the resource object of each type with an operation of its own.
 */
final class SchemaReachability
{
    /**
     * @param array<mixed> $document the document as `OpenApi::toArray()` gives it
     *
     * @return list<string> the schema components nothing reaches
     */
    public static function unreached(array $document, ServerMetadataInterface $server): array
    {
        $components = $document['components'] ?? null;
        $schemas = \is_array($components) ? ($components['schemas'] ?? null) : null;
        if (!\is_array($components) || !\is_array($schemas)) {
            return [];
        }

        unset($components['schemas']);
        $pending = self::named(['components' => $components] + $document, $schemas);
        $pending[] = 'ErrorDocument';
        foreach ($server->types() as $type) {
            if (OperationEnumerator::forType($type) !== []) {
                $pending[] = ComponentNaming::base($type->type()) . 'Resource';
            }
        }

        $reached = [];
        while ($pending !== []) {
            $name = \array_pop($pending);
            if (isset($reached[$name]) || !isset($schemas[$name])) {
                continue;
            }
            $reached[$name] = true;
            $pending = [...$pending, ...self::named($schemas[$name], $schemas)];
        }

        return \array_values(\array_map(\strval(...), \array_diff(\array_keys($schemas), \array_keys($reached))));
    }

    /**
     * The schema components `$node` names: by `$ref`, or by bare name inside a
     * discriminator mapping or a vendor extension.
     *
     * @param array<mixed> $schemas
     *
     * @return list<string>
     */
    private static function named(mixed $node, array $schemas, bool $loose = false): array
    {
        if (!\is_array($node)) {
            return [];
        }

        $names = [];
        foreach ($node as $key => $value) {
            $key = (string) $key;
            $inside = $loose || $key === 'mapping' || \str_starts_with($key, 'x-');
            if (!\is_string($value)) {
                $names = [...$names, ...self::named($value, $schemas, $inside)];

                continue;
            }
            if ($key !== '$ref' && !$inside) {
                continue;
            }
            $name = \str_starts_with($value, '#/components/schemas/') ? \explode('/', $value)[3] : $value;
            if (isset($schemas[$name])) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
