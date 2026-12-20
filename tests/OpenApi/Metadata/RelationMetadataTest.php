<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\OpenApi\Metadata;

use haddowg\JsonApi\OpenApi\Metadata\DeclaresRelationWriteDescription;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\WriteDescribedRelationInterface;
use haddowg\JsonApiBundle\OpenApi\Metadata\RelationMetadata;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('spec:openapi')]
final class RelationMetadataTest extends TestCase
{
    #[Test]
    public function itPassesOnTheDescriptionARelationDeclaresForItsWrites(): void
    {
        $relation = BelongsToMany::make('playlists', 'playlists')
            ->describedAs('The playlists this track is on.')
            ->describedAsOnWrite('A track is on a playlist at most once.')
            ->build();

        $metadata = new RelationMetadata($relation, null, []);

        self::assertInstanceOf(DeclaresRelationWriteDescription::class, $metadata);
        self::assertSame('A track is on a playlist at most once.', $metadata->writeDescription());
        self::assertSame('The playlists this track is on.', $metadata->description());
    }

    #[Test]
    public function aRelationDescribedOnlyForReadsDeclaresNoWriteDescription(): void
    {
        $relation = BelongsToMany::make('playlists', 'playlists')
            ->describedAs('The playlists this track is on.')
            ->build();

        $metadata = new RelationMetadata($relation, null, []);

        self::assertNull($metadata->writeDescription());
        self::assertSame('The playlists this track is on.', $metadata->description());
    }

    #[Test]
    public function aRelationThatCannotDescribeItsWritesDeclaresNone(): void
    {
        $relation = self::createStub(RelationInterface::class);
        self::assertNotInstanceOf(WriteDescribedRelationInterface::class, $relation);

        self::assertNull((new RelationMetadata($relation, null, []))->writeDescription());
    }
}
