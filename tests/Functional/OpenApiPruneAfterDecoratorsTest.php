<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional;

use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApiBundle\OpenApi\DocumentFactory;
use haddowg\JsonApiBundle\OpenApi\Metadata\MetadataSource;
use haddowg\JsonApiBundle\Tests\Functional\App\OpenApi\OpenApiTestKernel;
use haddowg\JsonApiBundle\Tests\Functional\App\OpenApi\ShelvesOverviewDecorator;
use haddowg\JsonApiBundle\Tests\Functional\Support\SchemaReachability;
use PHPUnit\Framework\Attributes\Test;

/**
 * The document drops the schema components nothing references, after the build-time
 * decorators have run. `shelves` serves no collection endpoint, so the projector's
 * `ShelvesCollection` goes unless a decorator's path references it.
 */
final class OpenApiPruneAfterDecoratorsTest extends JsonApiFunctionalTestCase
{
    protected static function getKernelClass(): string
    {
        return OpenApiTestKernel::class;
    }

    #[Test]
    public function aSchemaNoOperationUsesIsDropped(): void
    {
        $metadata = $this->metadata();
        $projected = (new OpenApiProjector())->projectUnpruned($metadata->forServer('default'))->document->components->schemas;
        self::assertArrayHasKey('ShelvesCollection', $projected);

        $document = (new DocumentFactory($metadata))->forServer();

        self::assertArrayNotHasKey('ShelvesCollection', $document->components->schemas);
        // A type with an operation of its own keeps its resource object.
        self::assertArrayHasKey('ShelvesResource', $document->components->schemas);
        self::assertSame([], SchemaReachability::unreached($document->toArray(), $metadata->forServer('default')));
    }

    #[Test]
    public function aBuildTimeDecoratorsReferenceKeepsTheSchemaAndWhatItReferences(): void
    {
        $metadata = $this->metadata();

        $document = (new DocumentFactory($metadata, decorators: [new ShelvesOverviewDecorator()]))->forServer();
        $schemas = $document->components->schemas;

        self::assertArrayHasKey('ShelvesCollection', $schemas);
        // Every reference in the kept schema resolves.
        $encoded = (string) \json_encode($document->toArray());
        \preg_match_all('~#\\\\/components\\\\/schemas\\\\/([A-Za-z0-9_]+)~', $encoded, $matches);
        self::assertSame([], \array_values(\array_diff(\array_unique($matches[1]), \array_map(\strval(...), \array_keys($schemas)))));
        // A schema the decorator did not reference is still dropped.
        self::assertArrayNotHasKey('ProductsResourceIdentifier', $schemas);
        // A schema the decorator added is the application's own, referenced or not.
        self::assertArrayHasKey('Glossary', $schemas);
    }

    #[Test]
    public function theCombinedDocumentPrunesAfterItsDecoratorsToo(): void
    {
        $metadata = $this->metadata();

        self::assertArrayNotHasKey('ShelvesCollection', (new DocumentFactory($metadata))->combined()->components->schemas);
        self::assertArrayHasKey('ShelvesCollection', (new DocumentFactory($metadata, decorators: [new ShelvesOverviewDecorator()]))->combined()->components->schemas);
    }

    private function metadata(): MetadataSource
    {
        $metadata = static::getContainer()->get(MetadataSource::class);
        self::assertInstanceOf(MetadataSource::class, $metadata);

        return $metadata;
    }
}
