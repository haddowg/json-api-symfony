<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\IdentifiedMorph;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
class AdvertiserResource extends AbstractResource
{
    public static string $type = 'advertisers';

    /**
     * A `MorphTo` resolves its target's serializer by the type the target reports.
     */
    public function getType(mixed $object): string
    {
        return $object instanceof IdentifiedAgency ? 'agencies' : static::$type;
    }

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('region', 'regions'),
            // Agencies let `home` be included, so a nested `target.home` is refused either way.
            BelongsTo::make('home', 'regions')->storedAs('region')->cannotBeIncluded(),
            BelongsTo::make('office', 'regions')->storedAs('region'),
        ];
    }

    /**
     * Leaves out `office`, and has nothing to say about `client`, which only agencies have.
     */
    public function getAllowedIncludePaths(): array
    {
        return ['region'];
    }

    /**
     * Refused on an advertiser's own endpoints, and on `/campaigns/{id}/target` when the
     * target is an advertiser.
     */
    public function getExcludedIncludePaths(): array
    {
        return ['region'];
    }
}
