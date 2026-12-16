<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\WriteNarrowing;

use haddowg\JsonApi\OpenApi\Schema;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Constraint\Comparison;
use haddowg\JsonApi\Resource\Constraint\Shape;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\ArrayList;
use haddowg\JsonApi\Resource\Field\ArrayListBuilder;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\IntegerBuilder;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\OneOf;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Field\StrBuilder;

/**
 * Every field narrows what an update may send, and task 1 stores a value outside each
 * narrowing.
 */
abstract class BaseWnTaskResource extends AbstractResource
{
    public static string $type = 'wn-tasks';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('state')->guaranteed()->readOnlyOnCreate()->enum(WnState::class)
                ->onUpdate(static fn(StrBuilder $field) => $field->in([WnState::Cancelled, WnState::Queued])),
            Str::make('label')->nullable(),
            Integer::make('priority')->nullable()->onUpdate(static fn(IntegerBuilder $field) => $field->max(5)),
            Integer::make('ceiling')->nullable()->onUpdate(static fn(IntegerBuilder $field) => $field->compareWith('priority', Comparison::GreaterThanOrEqual)),
            Str::make('note')->requiredOnUpdate(),
            Str::make('code')->nullable()->onUpdate(static fn(StrBuilder $field) => $field->pattern('^[a-z]+$')->maxLength(4)),
            // The condition reads another member of the request, so the rule judges the
            // stored reason of an update that left `reason` out.
            Str::make('reason')->nullable()->onUpdate(static fn(StrBuilder $field) => $field->when(
                static fn(mixed $value, ?JsonApiRequestInterface $request): bool => self::audits($request),
                static function (StrBuilder $field): void {
                    $field->minLength(5);
                },
            )),
            Str::make('slug')->nullable()
                ->onUpdate(static fn(StrBuilder $field) => $field->in(['alpha', 'beta']))
                ->fillUsing(static function (mixed $task, mixed $value): mixed {
                    \assert($task instanceof WnTask);
                    $task->slug = \is_string($value) ? 'filled-' . $value : null;

                    return $task;
                }),
            ArrayList::make('tags')->onUpdate(static fn(ArrayListBuilder $field) => $field->maxItems(2)),
            Obj::make('window')->nullable()->fields(
                Str::make('mode')->onUpdate(static fn(StrBuilder $field) => $field->in(['manual', 'auto'])),
                Integer::make('size')->nullable(),
            ),
            OneOf::make('step')->nullable()->discriminator('kind')
                ->variant('wait', Integer::make('seconds')->onUpdate(static fn(IntegerBuilder $field) => $field->max(60))),
            ArrayHash::make('contact')->nullable()->constrain(
                Shape::allOf(Schema::ofType('object')->withRequired(['address']))->onUpdate(),
            ),
            BelongsTo::make('parent', 'wn-tasks')->requiredOnUpdate(),
            HasMany::make('watchers', 'wn-tasks')->onUpdate(static fn(mixed $relation) => $relation->maxItems(1)),
        ];
    }

    private static function audits(?JsonApiRequestInterface $request): bool
    {
        $data = $request?->getResource();
        $attributes = \is_array($data) ? ($data['attributes'] ?? null) : null;

        return \is_array($attributes) && ($attributes['label'] ?? null) === 'Audited';
    }
}
