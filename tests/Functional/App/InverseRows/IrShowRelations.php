<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApiBundle\Attribute\AsJsonApiRelations;
use haddowg\JsonApiBundle\Server\RelationsProviderInterface;

#[AsJsonApiRelations(type: 'shows')]
final class IrShowRelations implements RelationsProviderInterface
{
    public function relations(): array
    {
        return [IrKernel::inverse('playlists', 'items')->countable()->withData()->build()];
    }
}
