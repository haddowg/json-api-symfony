<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\OpenApi\Metadata;

use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\OpenApi\Metadata\IncludePathResolver;
use haddowg\JsonApiBundle\Server\RelationsRegistry;
use haddowg\JsonApiBundle\Server\ResourceLocator;
use haddowg\JsonApiBundle\Server\ServerFactory;
use haddowg\JsonApiBundle\Server\TypeMetadataResolver;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Characterizes the {@see IncludePathResolver}: it walks the relation
 * graph to derive a type's includable `?include` paths, honouring per-relation
 * includability, the max-include-depth cap, the root allow-list, and the loop limit.
 */
#[Group('spec:openapi')]
final class IncludePathResolverTest extends TestCase
{
    #[Test]
    public function itWalksTheRelationGraphToTheDepthCap(): void
    {
        // articles -> author (people) -> company (companies); depth cap 3 allows the
        // two-hop path. A non-includable relation contributes nothing. Every reachable
        // type (people, companies, comments) is registered, so all survive the
        // serializability gate.
        [$resolver, $server] = $this->resolver(3, new IncArticle(), new IncPerson(), new IncCompany(), new IncComment());

        self::assertEqualsCanonicalizing(
            ['author', 'author.company', 'comments'],
            $resolver->pathsFor($server, 'articles'),
        );
    }

    #[Test]
    public function anExcludedPathAndEverythingBelowItIsNotAdvertised(): void
    {
        [$resolver, $server] = $this->resolver(3, new IncGuardedArticle(), new IncPerson(), new IncCompany(), new IncComment());

        // editor.company sits below the excluded editor, so it goes too.
        self::assertEqualsCanonicalizing(
            ['author', 'author.company', 'comments'],
            $resolver->pathsFor($server, 'guarded-articles'),
        );
    }

    #[Test]
    public function anExcludedDeepPathLeavesItsAncestorsAdvertised(): void
    {
        [$resolver, $server] = $this->resolver(3, new IncAuthorGuardedArticle(), new IncPerson(), new IncCompany(), new IncComment());

        self::assertEqualsCanonicalizing(['author', 'comments'], $resolver->pathsFor($server, 'author-guarded-articles'));
    }

    #[Test]
    public function aDepthCapOfOneStopsAtTheFirstHop(): void
    {
        [$resolver, $server] = $this->resolver(1, new IncArticle(), new IncPerson(), new IncCompany(), new IncComment());

        self::assertEqualsCanonicalizing(['author', 'comments'], $resolver->pathsFor($server, 'articles'));
    }

    #[Test]
    public function aRelationToATypeNotSerializableOnTheServerIsPruned(): void
    {
        // Same graph, but the `comments` type is NOT registered on this server — so an
        // `?include=comments` could hydrate nothing. The path is pruned even though the
        // relation is includable; `author`/`author.company` (registered) remain.
        [$resolver, $server] = $this->resolver(3, new IncArticle(), new IncPerson(), new IncCompany());

        self::assertEqualsCanonicalizing(
            ['author', 'author.company'],
            $resolver->pathsFor($server, 'articles'),
        );
    }

    #[Test]
    public function aSelfReferenceIsReEnteredAtMostTwice(): void
    {
        // The root counts as one appearance, so `cyclists` is descended into twice and
        // the third hop is advertised without being walked, well inside the cap of 5.
        [$resolver, $server] = $this->resolver(5, new IncSelfReferentialPerson());

        self::assertSame(['friends', 'friends.friends', 'friends.friends.friends'], $resolver->pathsFor($server, 'cyclists'));
    }

    #[Test]
    public function theDepthCapStillBoundsASelfReference(): void
    {
        [$resolver, $server] = $this->resolver(2, new IncSelfReferentialPerson());

        self::assertSame(['friends', 'friends.friends'], $resolver->pathsFor($server, 'cyclists'));
    }

    #[Test]
    public function aRelationBackToTheRootAdvertisesTheRootsOwnPathsThroughIt(): void
    {
        [$resolver, $server] = $this->resolver(2, new IncRun(), new IncCompany());

        self::assertEqualsCanonicalizing(
            ['retryOf', 'retryOf.retryOf', 'retryOf.startedBy', 'startedBy'],
            $resolver->pathsFor($server, 'runs'),
        );
    }

    #[Test]
    public function aMutualLoopTerminatesWithoutADepthCap(): void
    {
        // A cap of 0 is unlimited; each type is re-entered at most twice.
        [$resolver, $server] = $this->resolver(0, new IncLoopA(), new IncLoopB());

        self::assertSame(
            ['b', 'b.a', 'b.a.b', 'b.a.b.a', 'b.a.b.a.b', 'b.a.b.a.b.a'],
            $resolver->pathsFor($server, 'loop-as'),
        );
    }

    #[Test]
    public function aSingleTypeMorphRelationIsNotDescended(): void
    {
        // `subject` and `followers` are morphs over `people` alone, and `author` is a
        // BelongsTo to the same type. Only `author` is walked into, so adding a second
        // type to a morph later leaves the documented paths as they are.
        $story = new IncStory();
        [$resolver, $server] = $this->resolver(3, $story, new IncPerson(), new IncCompany());

        self::assertEqualsCanonicalizing(
            ['author', 'author.company', 'subject', 'followers'],
            $resolver->pathsFor($server, 'stories'),
        );
    }

    #[Test]
    public function aSingleTypeMorphRelatedEndpointAdvertisesNoIncludePaths(): void
    {
        $story = new IncStory();
        [$resolver, $server] = $this->resolver(3, $story, new IncPerson(), new IncCompany());

        $author = $story->relationNamed('author');
        $subject = $story->relationNamed('subject');
        $followers = $story->relationNamed('followers');
        self::assertNotNull($author);
        self::assertNotNull($subject);
        self::assertNotNull($followers);

        self::assertSame(['company'], $resolver->relatedPathsFor($server, $author));
        self::assertSame([], $resolver->relatedPathsFor($server, $subject));
        self::assertSame([], $resolver->relatedPathsFor($server, $followers));
    }

    /**
     * @return array{IncludePathResolver, \haddowg\JsonApi\Server\Server}
     */
    private function resolver(int $maxDepth, AbstractResource ...$resources): array
    {
        $byClass = [];
        $classes = [];
        foreach ($resources as $resource) {
            $byClass[$resource::class] = $resource;
            $classes[] = $resource::class;
        }

        $locator = new ResourceLocator($this->container($byClass), $classes);
        $types = new TypeMetadataResolver(new RelationsRegistry($this->container([])));

        $psr17 = new Psr17Factory();
        $handler = new class implements OperationHandlerInterface {
            public function handle(
                \haddowg\JsonApi\Operation\JsonApiOperationInterface $operation,
            ): \haddowg\JsonApi\Response\DataResponse|\haddowg\JsonApi\Response\MetaResponse|\haddowg\JsonApi\Response\RelatedResponse|\haddowg\JsonApi\Response\IdentifierResponse|\haddowg\JsonApi\Response\ErrorResponse {
                throw new \LogicException('never dispatches');
            }
        };

        $server = (new ServerFactory(
            $locator,
            $psr17,
            $psr17,
            'https://api.test',
            '1.1',
            $handler,
            maxIncludeDepth: $maxDepth,
            resourceClasses: $classes,
        ))->create();

        return [new IncludePathResolver($types), $server];
    }

    /**
     * @param array<string, object> $entries
     */
    private function container(array $entries): ContainerInterface
    {
        return new class ($entries) implements ContainerInterface {
            /**
             * @param array<string, object> $entries
             */
            public function __construct(private readonly array $entries) {}

            public function get(string $id): object
            {
                return $this->entries[$id] ?? throw new \LogicException(\sprintf('No service "%s".', $id));
            }

            public function has(string $id): bool
            {
                return isset($this->entries[$id]);
            }
        };
    }
}

final class IncArticle extends AbstractResource
{
    public static string $type = 'articles';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            BelongsTo::make('author', 'people'),
            HasMany::make('comments', 'comments'),
        ];
    }
}

final class IncGuardedArticle extends AbstractResource
{
    public static string $type = 'guarded-articles';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('author', 'people'),
            BelongsTo::make('editor', 'people'),
            HasMany::make('comments', 'comments'),
        ];
    }

    public function getExcludedIncludePaths(): array
    {
        return ['editor'];
    }
}

final class IncAuthorGuardedArticle extends AbstractResource
{
    public static string $type = 'author-guarded-articles';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('author', 'people'),
            HasMany::make('comments', 'comments'),
        ];
    }

    public function getExcludedIncludePaths(): array
    {
        return ['author.company'];
    }
}

final class IncPerson extends AbstractResource
{
    public static string $type = 'people';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('company', 'companies'),
            // Not includable: never advertised, never descended.
            BelongsTo::make('manager', 'people')->cannotBeIncluded(),
        ];
    }
}

final class IncStory extends AbstractResource
{
    public static string $type = 'stories';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('author', 'people'),
            MorphTo::make('subject', ['people']),
            MorphToMany::make('followers', ['people']),
        ];
    }
}

final class IncCompany extends AbstractResource
{
    public static string $type = 'companies';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }
}

final class IncComment extends AbstractResource
{
    public static string $type = 'comments';

    public function fields(): array
    {
        return [Id::make(), Str::make('body')];
    }
}

final class IncSelfReferentialPerson extends AbstractResource
{
    public static string $type = 'cyclists';

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('friends', 'cyclists'),
        ];
    }
}

final class IncRun extends AbstractResource
{
    public static string $type = 'runs';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsTo::make('retryOf', 'runs'),
            BelongsTo::make('startedBy', 'companies'),
        ];
    }
}

final class IncLoopA extends AbstractResource
{
    public static string $type = 'loop-as';

    public function fields(): array
    {
        return [Id::make(), BelongsTo::make('b', 'loop-bs')];
    }
}

final class IncLoopB extends AbstractResource
{
    public static string $type = 'loop-bs';

    public function fields(): array
    {
        return [Id::make(), HasMany::make('a', 'loop-as')];
    }
}
