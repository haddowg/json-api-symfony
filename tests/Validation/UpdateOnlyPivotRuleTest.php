<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Validation;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\IntegerBuilder;
use haddowg\JsonApi\Schema\ResourceIdentifier;
use haddowg\JsonApiBundle\Server\IdEncoderResolver;
use haddowg\JsonApiBundle\Server\ResourceLocator;
use haddowg\JsonApiBundle\Validation\ConstraintTranslator;
use haddowg\JsonApiBundle\Validation\JsonPointerBuilder;
use haddowg\JsonApiBundle\Validation\ResourceValidator;
use haddowg\JsonApiBundle\Validation\ValidationFailed;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Validator\Validation;

/**
 * A pivot field's rule declared for updates judges what a member sends for a row it
 * already has, and leaves alone the stored value of a pivot member it left out. Track `t1`
 * is in the playlist with a rank and a weight outside those rules.
 */
final class UpdateOnlyPivotRuleTest extends TestCase
{
    private const array STORED = ['t1' => ['position' => 4, 'rank' => 9, 'weight' => 2]];

    #[Test]
    public function aStoredPivotValueTheMemberLeftOutIsNotJudged(): void
    {
        self::assertSame([], $this->documentViolations(['label' => 1]));
        self::assertSame([], $this->endpointViolations(['label' => 1]));
    }

    #[Test]
    public function aSentPivotValueIsJudged(): void
    {
        self::assertSame(
            [['This value should be less than or equal to 5.', '/data/relationships/tracks/data/0/meta/pivot/rank']],
            $this->documentViolations(['rank' => 9]),
        );
        self::assertSame(
            [['This value should be less than or equal to 5.', '/data/0/meta/pivot/rank']],
            $this->endpointViolations(['rank' => 9]),
        );
    }

    #[Test]
    public function aComparisonRunsWhenEitherSideIsSent(): void
    {
        // weight >= position, with a stored weight of 2.
        self::assertSame(
            [['This value should be greater than or equal to the value of "position".', '/data/relationships/tracks/data/0/meta/pivot/weight']],
            $this->documentViolations(['position' => 3]),
        );
        self::assertSame(
            [['This value should be greater than or equal to the value of "position".', '/data/0/meta/pivot/weight']],
            $this->endpointViolations(['weight' => 3]),
        );
        self::assertSame([], $this->documentViolations(['weight' => 4]));
    }

    #[Test]
    public function aNewMemberIsOutsideTheUpdateRules(): void
    {
        self::assertSame([], $this->documentViolations(['rank' => 9, 'position' => 4, 'weight' => 2], 't2'));
    }

    /**
     * @param array<string, mixed> $pivot
     *
     * @return list<array{0: ?string, 1: ?string}>
     */
    private function documentViolations(array $pivot, string $id = 't1'): array
    {
        $body = ['data' => ['type' => 'playlists', 'id' => '7', 'relationships' => [
            'tracks' => ['data' => [['type' => 'tracks', 'id' => $id, 'meta' => ['pivot' => $pivot]]]],
        ]]];
        $request = new JsonApiRequest(
            (new ServerRequest('PATCH', '/playlists/7', ['Content-Type' => 'application/vnd.api+json']))->withParsedBody($body),
        );

        return $this->violations(fn() => $this->validator()->validate($this->resource(), $request, creating: false, existingPivots: ['tracks' => self::STORED]));
    }

    /**
     * @param array<string, mixed> $pivot
     *
     * @return list<array{0: ?string, 1: ?string}>
     */
    private function endpointViolations(array $pivot): array
    {
        $relation = $this->resource()->relationNamed('tracks');
        self::assertNotNull($relation);

        return $this->violations(fn() => $this->validator()->validateRelationshipLinkage(
            $relation,
            new ToManyRelationship([new ResourceIdentifier('tracks', 't1', meta: ['pivot' => $pivot])]),
            existingPivot: self::STORED,
        ));
    }

    /**
     * @param \Closure(): void $validate
     *
     * @return list<array{0: ?string, 1: ?string}>
     */
    private function violations(\Closure $validate): array
    {
        try {
            $validate();
        } catch (ValidationFailed $exception) {
            return \array_map(static fn($error): array => [$error->detail, $error->source?->pointer], $exception->getErrors());
        }

        return [];
    }

    private function resource(): AbstractResource
    {
        return new class extends AbstractResource {
            public static string $type = 'playlists';

            public function fields(): array
            {
                return [
                    Id::make(),
                    BelongsToMany::make('tracks', 'tracks')->fields(
                        Integer::make('position'),
                        Integer::make('label')->nullable(),
                        Integer::make('rank')->onUpdate(static fn(IntegerBuilder $field) => $field->max(5)),
                        Integer::make('weight')->onUpdate(static fn(IntegerBuilder $field) => $field->compareWith('position', Comparison::GreaterThanOrEqual)),
                    ),
                ];
            }
        };
    }

    private function validator(): ResourceValidator
    {
        return new ResourceValidator(
            Validation::createValidator(),
            new ConstraintTranslator(),
            new JsonPointerBuilder(),
            new IdEncoderResolver(new ResourceLocator(new Container(), [])),
        );
    }
}
