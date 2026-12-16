<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\LinkBudget;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Obj;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * A book that reads its publisher for an attribute, renders its reviews' linkage and
 * renders its address and the address's country as one attribute.
 */
#[AsJsonApiResource(entity: LbBook::class)]
final class LbBookResource extends AbstractResource
{
    public static string $type = 'lb-books';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('title'),
            Str::make('publisherName')->storedAs('name')->on('publisher')->readOnly(),
            Obj::make('origin')
                ->fields(Str::make('city'), Str::make('country'))
                ->extractUsing(static fn(LbBook $book): ?array => $book->address === null ? null : ['city' => $book->address->city, 'country' => $book->address->country->name])
                ->nullable()
                ->readOnly(),
            BelongsTo::make('publisher', 'lb-publishers'),
            HasMany::make('reviews', 'lb-reviews')->withData(),
        ];
    }
}
