<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Badges, whose id is a slug column rather than the composite key, so rendering it reads
 * more than an unloaded row holds.
 */
#[AsJsonApiResource(readOnly: true)]
final class ClBadgeResource extends AbstractResource
{
    public static string $type = 'cl-badges';

    public function fields(): array
    {
        return [
            Id::make()->storedAs('slug'),
            Str::make('label'),
        ];
    }
}
