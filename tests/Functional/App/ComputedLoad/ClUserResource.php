<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
final class ClUserResource extends AbstractResource
{
    public static string $type = 'cl-users';

    public function getType(mixed $object): string
    {
        return $object instanceof ClUser ? static::$type : '';
    }

    public function filters(): array
    {
        return [Where::make('name')];
    }

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name')->sortable(),
        ];
    }
}
