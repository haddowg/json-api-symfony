<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

#[AsJsonApiResource(entity: HoSettings::class)]
final class HoSettingsResource extends AbstractResource
{
    public static string $type = 'ho-settings';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('theme'),
        ];
    }
}
