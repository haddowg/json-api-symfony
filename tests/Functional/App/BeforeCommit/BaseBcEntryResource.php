<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\BeforeCommit;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\NamesParentsToValidateInterface;
use haddowg\JsonApiBundle\Hook\ResourceLifecycleHooksInterface;
use haddowg\JsonApiBundle\Hook\ResourceLifecycleHooksTrait;

/**
 * An entry names its parent to check, or with {@see BcScenario::$queueFromHook} queues it
 * from its beforeSave() hook.
 */
abstract class BaseBcEntryResource extends AbstractResource implements NamesParentsToValidateInterface, ResourceLifecycleHooksInterface
{
    use ResourceLifecycleHooksTrait;

    public static string $type = 'bcEntries';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('kind'),
            Str::make('label'),
            BelongsTo::make('parent', 'bcParents')->nullable(),
        ];
    }

    public function getType(mixed $object): string
    {
        return $object instanceof BcEntry ? static::$type : '';
    }

    public function parentsToValidate(object $entity, HookContext $context): iterable
    {
        \assert($entity instanceof BcEntry);

        return BcScenario::$nameParents && $entity->parent !== null ? [$entity->parent] : [];
    }

    public function beforeSave(object $entity, bool $creating, HookContext $context): void
    {
        \assert($entity instanceof BcEntry);
        if (BcScenario::$queueFromHook && $entity->parent !== null) {
            $context->validateBeforeCommit($entity->parent);
        }
    }
}
