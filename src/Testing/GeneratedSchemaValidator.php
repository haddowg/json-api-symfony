<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Testing;

use haddowg\JsonApi\OpenApi\ComponentNaming;
use Opis\JsonSchema\ValidationResult;
use Opis\JsonSchema\Validator;

/**
 * Validates data against the schema components of one generated OpenAPI document.
 *
 * opis walks the whole document the first time a validator reads it, which costs far more
 * than validating a response, and keeps what it parsed on that validator. {@see for()}
 * therefore hands back the validator it made before for the same document and fieldsets.
 * Documents are compared by content, as a test usually builds its own copy of the one the
 * test before it used, while a document that differs in any way gets its own validator.
 *
 * @internal used by {@see SchemaConformanceTrait}
 */
final class GeneratedSchemaValidator
{
    private const string DOCUMENT_ID = 'urn:haddowg:json-api:openapi:conformance';

    /** Each validator holds a parsed document, so only the most recently used are kept. */
    private const int KEPT = 8;

    /** @var array<string, self> least recently used first */
    private static array $validators = [];

    /** @var \WeakMap<\stdClass, string>|null */
    private static ?\WeakMap $hashes = null;

    private readonly Validator $validator;

    private function __construct(private readonly \stdClass $document)
    {
        $this->validator = new Validator();
        $resolver = $this->validator->resolver();
        \assert($resolver !== null);
        $resolver->registerRaw($document, self::DOCUMENT_ID);
    }

    /**
     * @param \stdClass                   $document  not to be modified afterwards
     * @param array<string, list<string>> $fieldsets the sparse fieldsets to relax the document for, normalized by {@see SparseFieldsetSchema::normalize()}
     */
    public static function for(\stdClass $document, array $fieldsets = []): self
    {
        self::$hashes ??= new \WeakMap();
        $hash = self::$hashes[$document] ??= \hash('xxh128', \json_encode($document, \JSON_THROW_ON_ERROR));

        $key = $hash . \json_encode($fieldsets, \JSON_THROW_ON_ERROR);
        $validator = self::$validators[$key] ?? new self(SparseFieldsetSchema::relax($document, $fieldsets));

        unset(self::$validators[$key]);
        self::$validators[$key] = $validator;
        if (\count(self::$validators) > self::KEPT) {
            \array_shift(self::$validators);
        }

        return $validator;
    }

    public function has(string $component): bool
    {
        $schemas = $this->document->components->schemas ?? null;

        return $schemas instanceof \stdClass && isset($schemas->{$component});
    }

    public function validate(mixed $data, string $component): ValidationResult
    {
        return $this->validator->validate($data, self::DOCUMENT_ID . ComponentNaming::schemaRef($component));
    }
}
