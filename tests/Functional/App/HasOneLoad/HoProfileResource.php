<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\HasOneLoad;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

#[AsJsonApiResource(entity: HoProfile::class)]
final class HoProfileResource extends AbstractResource
{
    public static string $type = 'ho-profiles';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('bio'),
            BelongsTo::make('account', 'ho-accounts')->nullable(),
        ];
    }
}
