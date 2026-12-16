<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\Doctrine;

use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\BaseMrShelfResource;
use haddowg\JsonApiBundle\Tests\Functional\App\MemberMoveRule\MrShelf;

/**
 * Adds `stock`, the inverse side of a one-to-many the Doctrine persister writes.
 */
#[AsJsonApiResource(entity: MrShelf::class)]
final class MrShelfResource extends BaseMrShelfResource
{
    public function fields(): array
    {
        return [...parent::fields(), HasMany::make('stock', 'mr-books')];
    }
}
