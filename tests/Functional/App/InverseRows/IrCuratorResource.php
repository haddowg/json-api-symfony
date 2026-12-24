<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

final class IrCuratorResource extends AbstractResource
{
    public static string $type = 'curators';

    public function fields(): array
    {
        return [Id::make()->numeric(), Str::make('name')];
    }
}
