<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Folders whose computed `owner` sits one include level below the imports.
 */
#[AsJsonApiResource(readOnly: true)]
final class ClFolderResource extends AbstractResource
{
    public static string $type = 'cl-folders';

    public function __construct(private readonly ClLookup $lookup) {}

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('owner', 'cl-users')
                ->extractUsing(function (mixed $folder): ?object {
                    ClCalls::count('owner');

                    return $folder instanceof ClFolder ? $this->lookup->user($folder->ownerId) : null;
                })
                ->readOnly(),
        ];
    }
}
