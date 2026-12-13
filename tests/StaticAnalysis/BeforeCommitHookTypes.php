<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\StaticAnalysis;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApiBundle\Action\ActionContext;
use haddowg\JsonApiBundle\Event\BeforeCommitEvent;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\NamesParentsToValidateInterface;
use haddowg\JsonApiBundle\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiBundle\Validation\ValidationFailed;

/**
 * Never executed. phpstan-hooks.neon analyses it with PHPStan's default settings, as an
 * application would, so a before-commit interface an application can't implement as
 * documented fails the `composer phpstan` run.
 */
final class BeforeCommitHookTypes extends AbstractResource implements ValidatesBeforeCommitInterface, NamesParentsToValidateInterface
{
    public static string $type = 'albums';

    public function fields(): array
    {
        return [Id::make()];
    }

    public function validateBeforeCommit(object $entity, HookContext $context): void
    {
        if (!$entity instanceof HookAlbum || $entity->children->count() > 0) {
            return;
        }

        throw new ValidationFailed([new Error(status: '422', title: 'An album needs a track', source: ErrorSource::fromPointer('/data/relationships/children'))]);
    }

    /**
     * @return \Generator<int, HookAlbum>
     */
    public function parentsToValidate(object $entity, HookContext $context): \Generator
    {
        if ($entity instanceof HookAlbum && $entity->parent !== null) {
            $context->validateBeforeCommit($entity->parent);

            yield $entity->parent;
        }
    }

    public static function fromAnAction(ActionContext $context): void
    {
        $album = $context->entity();
        if ($album instanceof HookAlbum) {
            $context->validateBeforeCommit($album);
        }
    }

    public static function fromASubscriber(BeforeCommitEvent $event): void
    {
        if ($event->type === 'albums' && $event->entity instanceof HookAlbum) {
            $event->context->validateBeforeCommit($event->entity);
        }
    }
}
