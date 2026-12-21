<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\AlternateKey;

use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Albums with no filter or sort reaching through their artist, for a kernel whose artists
 * another provider scopes.
 */
#[AsJsonApiResource(entity: AkAlbum::class)]
final class AkUnreachingAlbumResource extends AkAlbumResource
{
    public function filters(): array
    {
        return [WhereIdIn::make()];
    }

    public function sorts(): array
    {
        return [SortByField::make('title')];
    }
}
