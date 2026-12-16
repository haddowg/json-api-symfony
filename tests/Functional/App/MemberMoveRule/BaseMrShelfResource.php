<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * `mr-shelves`, taking books through three of their foreign keys: `books` by `shelf`,
 * `loans` by `borrower` and the to-one `featured` by `featuredOn`.
 */
abstract class BaseMrShelfResource extends AbstractResource
{
    public static string $type = 'mr-shelves';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('books', 'mr-books', 'shelf'),
            HasMany::make('loans', 'mr-books', 'borrower'),
            HasOne::make('featured', 'mr-books', 'featuredOn')->nullable(),
        ];
    }
}
