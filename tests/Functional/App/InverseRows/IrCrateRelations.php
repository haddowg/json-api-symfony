<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApiBundle\Attribute\AsJsonApiRelations;
use haddowg\JsonApiBundle\Server\RelationsProviderInterface;

#[AsJsonApiRelations(type: 'crates', server: ['default', 'archive'])]
final class IrCrateRelations implements RelationsProviderInterface
{
    public function relations(): array
    {
        return [
            MorphToMany::make('items', ['tracks'])
                ->through(\stdClass::class)
                ->identifiedByRows(owner: 'crate', type: 'itemType', id: 'itemId', typeMap: ['track' => 'tracks'])
                ->fillUsing(static fn(mixed $crate): mixed => $crate)
                ->fields(Integer::make('depth'))
                ->build(),
        ];
    }
}
