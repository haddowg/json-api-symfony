<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiBundle\Validation\ValidationFailed;

/**
 * A parent is valid with exactly one `main` entry and a name other than `invalid`.
 */
abstract class BaseBcParentResource extends AbstractResource implements ValidatesBeforeCommitInterface
{
    public static string $type = 'bcParents';

    public function __construct(private readonly BcEntries $entries) {}

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('entries', 'bcEntries', 'parent'),
        ];
    }

    public function getType(mixed $object): string
    {
        return $object instanceof BcParent ? static::$type : '';
    }

    public function validateBeforeCommit(object $entity, HookContext $context): void
    {
        \assert($entity instanceof BcParent);
        BcScenario::$checked[] = $entity->name;
        BcScenario::$checkedPaths[] = $context->request->getUri()->getPath();

        $errors = [];
        if ($entity->name === 'invalid') {
            $errors[] = new Error(status: '422', code: 'NAME_INVALID', title: 'Invalid name', source: ErrorSource::fromPointer('/data/attributes/name'));
        }

        $mains = $this->entries->mainCount($entity);
        if ($mains !== 1) {
            $errors[] = new Error(status: '422', code: 'ONE_MAIN_ENTRY', title: 'A parent needs exactly one main entry', detail: \sprintf('It has %d.', $mains), source: ErrorSource::fromPointer('/data/relationships/entries'));
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }
}
