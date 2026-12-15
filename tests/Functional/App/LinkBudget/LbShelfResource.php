<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * A shelf reaching the same books three ways: through a link entity identified by its
 * two associations, through one with an id of its own, and over a plain join table.
 * Each renders its linkage on every read, so a read without an include loads it too.
 */
#[AsJsonApiResource(entity: LbShelf::class)]
final class LbShelfResource extends AbstractResource
{
    public static string $type = 'lb-shelves';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsToMany::make('books', 'lb-books')
                ->through(LbPlacement::class)
                ->fields(DateTime::make('createdAt')->readOnly())
                ->withData(),
            BelongsToMany::make('slotBooks', 'lb-books')
                ->through(LbSlot::class)
                ->fields(DateTime::make('createdAt')->readOnly())
                ->withData(),
            BelongsToMany::make('plainBooks', 'lb-books')->withData(),
        ];
    }
}
