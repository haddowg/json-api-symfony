<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseEncoded;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;

final class IeShelfResource extends AbstractResource
{
    public static string $type = 'shelves';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('name'),
            MorphToMany::make('items', ['mixtapes'])
                ->through(IeShelfItem::class)
                ->identifiedByRows(owner: 'shelf', type: 'itemType', id: 'itemId', typeMap: ['mixtape' => 'mixtapes'])
                ->fillUsing(static fn(mixed $shelf): mixed => $shelf),
        ];
    }
}
