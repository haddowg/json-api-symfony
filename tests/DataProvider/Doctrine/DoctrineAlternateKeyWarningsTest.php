<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\DataProvider\Doctrine;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApiBundle\DataProvider\Doctrine\DoctrineAlternateKeyWarnings;
use haddowg\JsonApiBundle\Tests\DataProvider\Doctrine\AlternateKey\LooseKeyEntity;
use haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey\AkArtist;
use haddowg\JsonApiBundle\Tests\Functional\App\IdMatrix\PrefixUuidEncoder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DoctrineAlternateKeyWarningsTest extends TestCase
{
    #[Test]
    public function anAlternateKeyWithNoUniqueMappingIsWarnedAbout(): void
    {
        $warnings = DoctrineAlternateKeyWarnings::of('loose', Id::make('code')->build(), self::metadata(LooseKeyEntity::class), [], static fn(): ?bool => null);

        self::assertCount(1, $warnings);
        self::assertStringContainsString('"loose" is read from "code"', $warnings[0]);
    }

    #[Test]
    public function aUniqueColumnOrIndexOrThePrimaryKeyIsNot(): void
    {
        $none = static fn(): ?bool => null;
        self::assertSame([], DoctrineAlternateKeyWarnings::of('loose', Id::make('slug')->build(), self::metadata(LooseKeyEntity::class), [], $none));
        self::assertSame([], DoctrineAlternateKeyWarnings::of('artists', Id::make('identifier')->build(), self::metadata(AkArtist::class), [], $none));
        self::assertSame([], DoctrineAlternateKeyWarnings::of('loose', Id::make()->build(), self::metadata(LooseKeyEntity::class), [], $none));
    }

    #[Test]
    public function aComputedIdWithNoEncoderIsWarnedAbout(): void
    {
        $computed = Id::make()->computed()->extractUsing(static fn(): string => 'x')->build();
        $warnings = DoctrineAlternateKeyWarnings::of('loose', $computed, self::metadata(LooseKeyEntity::class), [], static fn(): ?bool => null);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('has no encoder', $warnings[0]);

        $encoded = Id::make()->computed()->extractUsing(static fn(): string => 'x')->encodeUsing(new PrefixUuidEncoder())->build();
        self::assertSame([], DoctrineAlternateKeyWarnings::of('loose', $encoded, self::metadata(LooseKeyEntity::class), [], static fn(): ?bool => null));
    }

    #[Test]
    public function storingAlternateKeysOfTypesWithNoneIsWarnedAbout(): void
    {
        $relation = MorphTo::make('subject', ['a', 'b', 'c'])->identifiedByColumns(type: 'subjectType', id: 'subjectId')->storesAlternateKeys()->build();
        $metadata = self::metadata(LooseKeyEntity::class);

        $warnings = DoctrineAlternateKeyWarnings::of('loose', Id::make()->build(), $metadata, [$relation], static fn(string $type): ?bool => $type === 'c' ? null : false);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Relation "subject" of type "loose" declares storesAlternateKeys()', $warnings[0]);

        self::assertSame([], DoctrineAlternateKeyWarnings::of('loose', Id::make()->build(), $metadata, [$relation], static fn(string $type): bool => $type === 'b'));
    }

    /**
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private static function metadata(string $class): ClassMetadata
    {
        $metadata = new ClassMetadata($class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        (new AttributeDriver([\dirname((string) (new \ReflectionClass($class))->getFileName())]))->loadMetadataForClass($class, $metadata);

        return $metadata;
    }
}
