<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\ComputedLoad;

use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;

/**
 * Folders whose computed `owner` sits one include level below the imports, and whose
 * computed `contents` returns the lazy `imports` collection whole.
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
            HasMany::make('contents', 'cl-imports')
                ->extractUsing(static function (mixed $folder): mixed {
                    ClCalls::count('contents');

                    return $folder instanceof ClFolder ? $folder->imports : [];
                })
                ->withData()
                ->readOnly(),
            // Computed and lazy: its closure runs only when a document asks for the value.
            HasMany::make('recent', 'cl-imports')
                ->extractUsing(static function (mixed $folder): mixed {
                    ClCalls::count('recent');

                    return $folder instanceof ClFolder ? $folder->imports : [];
                })
                ->withoutRelationshipEndpoint()
                ->readOnly(),
            HasOne::make('keeper', 'cl-users')
                ->extractUsing(function (mixed $folder): ?object {
                    ClCalls::count('keeper');

                    return $folder instanceof ClFolder ? $this->lookup->user($folder->ownerId) : null;
                })
                ->readOnly(),
            // No endpoint, so no link: its data is all there is to render.
            HasMany::make('unlinked', 'cl-imports')
                ->extractUsing(static function (mixed $folder): mixed {
                    ClCalls::count('unlinked');

                    return $folder instanceof ClFolder ? $folder->imports : [];
                })
                ->withoutRelatedEndpoint()
                ->withoutRelationshipEndpoint()
                ->readOnly(),
            // A plain lazy association: its linkage renders once the collection is loaded.
            HasMany::make('imports', 'cl-imports')
                ->paginate(PagePaginator::make()->withDefaultPerPage(1))
                ->readOnly(),
            BelongsTo::make('owner', 'cl-users')
                ->extractUsing(function (mixed $folder): ?object {
                    ClCalls::count('owner');

                    return $folder instanceof ClFolder ? $this->lookup->user($folder->ownerId) : null;
                })
                ->readOnly(),
        ];
    }
}
