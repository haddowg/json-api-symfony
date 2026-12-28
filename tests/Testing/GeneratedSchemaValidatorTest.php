<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Testing;

use haddowg\JsonApiBundle\Testing\GeneratedSchemaValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(GeneratedSchemaValidator::class)]
#[Group('spec:openapi')]
final class GeneratedSchemaValidatorTest extends TestCase
{
    #[Test]
    public function anEqualDocumentReusesTheValidator(): void
    {
        self::assertSame(
            GeneratedSchemaValidator::for(self::document()),
            GeneratedSchemaValidator::for(self::document()),
            'Two builds of one document are parsed once.',
        );
    }

    #[Test]
    public function aDocumentThatDiffersIsValidatedAgainstItsOwnSchemas(): void
    {
        $vinyl = self::album(['title' => 'Kid A', 'format' => 'vinyl']);

        self::assertFalse(GeneratedSchemaValidator::for(self::document(['cd']))->validate($vinyl, 'AlbumsResource')->isValid());
        self::assertTrue(GeneratedSchemaValidator::for(self::document(['cd', 'vinyl']))->validate($vinyl, 'AlbumsResource')->isValid());
        self::assertFalse(GeneratedSchemaValidator::for(self::document(['cd']))->validate($vinyl, 'AlbumsResource')->isValid());
    }

    #[Test]
    public function fieldsetsRelaxOnlyTheirOwnValidator(): void
    {
        $document = self::document();
        $titleOnly = self::album(['title' => 'Kid A']);

        self::assertFalse(GeneratedSchemaValidator::for($document)->validate($titleOnly, 'AlbumsResource')->isValid());
        self::assertTrue(GeneratedSchemaValidator::for($document, ['albums' => ['title']])->validate($titleOnly, 'AlbumsResource')->isValid());
        self::assertFalse(GeneratedSchemaValidator::for($document, ['albums' => ['format']])->validate($titleOnly, 'AlbumsResource')->isValid());
        self::assertFalse(GeneratedSchemaValidator::for($document)->validate($titleOnly, 'AlbumsResource')->isValid());
    }

    #[Test]
    public function aReusedValidatorStillJudgesEachValue(): void
    {
        $validator = GeneratedSchemaValidator::for(self::document());
        $valid = self::album(['title' => 'Kid A', 'format' => 'cd']);
        $invalid = self::album(['title' => 7, 'format' => 'cd']);

        self::assertTrue($validator->validate($valid, 'AlbumsResource')->isValid());
        self::assertFalse($validator->validate($invalid, 'AlbumsResource')->isValid());
        self::assertTrue($validator->validate($valid, 'AlbumsResource')->isValid());
    }

    #[Test]
    public function onlyTheMostRecentlyUsedValidatorsAreKept(): void
    {
        $used = GeneratedSchemaValidator::for(self::document(['used']));
        $forgotten = \WeakReference::create(GeneratedSchemaValidator::for(self::document(['forgotten'])));

        for ($i = 0; $i < 20; ++$i) {
            GeneratedSchemaValidator::for(self::document(['format-' . $i]));
            self::assertSame($used, GeneratedSchemaValidator::for(self::document(['used'])));
        }
        \gc_collect_cycles();

        self::assertNull($forgotten->get());
    }

    #[Test]
    public function itSaysWhichComponentsTheDocumentHas(): void
    {
        self::assertTrue(GeneratedSchemaValidator::for(self::document())->has('AlbumsResource'));
        self::assertFalse(GeneratedSchemaValidator::for(self::document())->has('ArtistsResource'));
        self::assertFalse(GeneratedSchemaValidator::for(new \stdClass())->has('AlbumsResource'));
    }

    /**
     * @param list<string> $formats
     */
    private static function document(array $formats = ['cd']): \stdClass
    {
        return self::object(['components' => ['schemas' => ['AlbumsResource' => [
            'type' => 'object',
            'required' => ['type', 'attributes'],
            'properties' => [
                'type' => ['const' => 'albums'],
                'attributes' => [
                    'type' => 'object',
                    'required' => ['title', 'format'],
                    'properties' => ['title' => ['type' => 'string'], 'format' => ['enum' => $formats]],
                ],
            ],
        ]]]]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private static function album(array $attributes): \stdClass
    {
        return self::object(['type' => 'albums', 'attributes' => $attributes]);
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function object(array $value): \stdClass
    {
        $object = \json_decode(\json_encode($value, \JSON_THROW_ON_ERROR), false, 512, \JSON_THROW_ON_ERROR);
        \assert($object instanceof \stdClass);

        return $object;
    }
}
